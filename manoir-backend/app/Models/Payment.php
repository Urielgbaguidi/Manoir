<?php

namespace App\Models;

use App\Models\Concerns\TracksActivity;
use App\Services\Payments\PaymentChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

class Payment extends Model
{
    use TracksActivity;

    /** Attributs notes au journal d'activite. */
    protected const LOGGED_ATTRIBUTES = [
        'amount',
        'provider',
        'status',
        'invoice_number',
    ];

    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    /**
     * Argent recu pour une demande qui n'etait plus payable (delai depasse,
     * reservation annulee, sejour deja paye) : rien n'est confirme, a
     * l'administration de rembourser.
     */
    public const STATUS_TO_REFUND = 'to_refund';

    /**
     * `provider_status` d'un essai refuse ou annule par le client : le paiement
     * est en echec, mais le prestataire accepte un nouvel essai.
     */
    public const PROVIDER_DECLINED = 'DECLINED';

    /** Transaction annulee par le client avant de payer : le paiement reste en attente. */
    public const PROVIDER_ABANDONED = 'ABANDONED';

    public const TYPE_STAY = 'stay';

    public const TYPE_EXTENSION = 'extension';

    protected $fillable = [
        'reservation_id',
        'stay_extension_id',
        'payment_method',
        'provider',
        'channel',
        'transaction_id',
        'idempotency_key',
        'provider_reference',
        'payment_type',
        'invoice_number',
        'status',
        'provider_status',
        'failure_reason',
        'amount',
        'metadata',
        'paid_at',
        'last_checked_at',
    ];

    /**
     * La requete envoyee au prestataire (conservee pour la rejouer a l'identique)
     * et la cle d'idempotence restent internes.
     *
     * @var array<int, string>
     */
    protected $hidden = ['metadata', 'idempotency_key'];

    /** @var array<int, string> */
    protected $appends = ['method'];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'paid_at' => 'datetime',
            'last_checked_at' => 'datetime',
            'amount' => 'integer',
        ];
    }

    /**
     * MOBILE, CARD ou WALLET, d'apres l'operateur utilise. Sans operateur
     * connu : le Mobile Money simule par le SDK FeexPay (sandbox), ou le moyen
     * choisi dans l'ancien parcours. Null tant que rien ne permet de le dire.
     *
     * @return Attribute<string|null, never>
     */
    protected function method(): Attribute
    {
        return Attribute::get(fn () => PaymentChannel::method($this->channel) ?? match (true) {
            isset($this->metadata['unverified_widget_result']) && $this->channel === null => PaymentChannel::METHOD_MOBILE,
            $this->payment_method === 'card' => PaymentChannel::METHOD_CARD,
            $this->payment_method === 'mobile_money' => PaymentChannel::METHOD_MOBILE,
            default => null,
        });
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function stayExtension(): BelongsTo
    {
        return $this->belongsTo(StayExtension::class);
    }

    public function voucher(): HasOne
    {
        return $this->hasOne(StayVoucher::class);
    }

    /**
     * Facture qui prouve ce paiement : son propre bon, sinon, pour une
     * prolongation reglee, la facture du sejour qu'elle a mise a jour.
     */
    public function invoiceVoucher(): ?StayVoucher
    {
        if ($this->voucher) {
            return $this->voucher;
        }

        if ($this->stay_extension_id === null || $this->status !== self::STATUS_SUCCESS) {
            return null;
        }

        return $this->reservation?->stayVoucher;
    }

    /** Page du site ou le client revient apres la page du prestataire. */
    public function returnUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/')
            ."/espace-client/reservations?reservation={$this->reservation_id}&payment={$this->id}";
    }

    /**
     * Plus rien ne peut changer. Un essai refuse ou annule n'est pas definitif :
     * le client peut encore payer la meme transaction.
     */
    public function isFinal(): bool
    {
        return $this->isReceived()
            || ($this->status === self::STATUS_FAILED && $this->provider_status !== self::PROVIDER_DECLINED);
    }

    /** L'argent a ete encaisse, que le sejour soit confirme ou a rembourser. */
    public function isReceived(): bool
    {
        return in_array($this->status, [self::STATUS_SUCCESS, self::STATUS_TO_REFUND], true);
    }

    /**
     * Pourquoi l'argent recu ne confirme rien, en fin de phrase (« ... alors que
     * le delai de paiement etait depasse »).
     */
    public function refundReason(): string
    {
        $status = $this->stay_extension_id ? $this->stayExtension?->status : $this->reservation?->status;

        return match ($status) {
            'ANNULEE', 'REMBOURSEE' => 'la demande avait été annulée',
            'REFUSEE' => 'la demande avait été refusée',
            'SEJOUR_PAYE', 'LIBEREE', 'PAYEE' => 'ce séjour était déjà payé',
            default => 'le délai de paiement était dépassé',
        };
    }

    /** Envoi du paiement par le client ; null si la fenetre a seulement ete ouverte. */
    public function submittedAt(): ?Carbon
    {
        $submittedAt = $this->metadata['submitted_at'] ?? null;

        return is_string($submittedAt) ? Carbon::parse($submittedAt) : null;
    }

    /**
     * Paiements envoyes par le client et pas encore conclus par le prestataire.
     * Une fenetre simplement ouverte n'en fait pas partie.
     *
     * @param  Builder<Payment>  $query
     */
    public function scopeUnderway(Builder $query): void
    {
        $query->where('status', self::STATUS_PENDING)->whereNotNull('metadata->submitted_at');
    }

    /**
     * Paiements qui peuvent encore aboutir (contraire de isFinal()).
     *
     * @param  Builder<Payment>  $query
     */
    public function scopeOpen(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('status', self::STATUS_PENDING)
            ->orWhere(fn (Builder $query) => $query
                ->where('status', self::STATUS_FAILED)
                ->where('provider_status', self::PROVIDER_DECLINED)));
    }
}
