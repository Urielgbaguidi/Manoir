<?php

namespace App\Models;

use App\Services\Payments\PaymentChannel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Payment extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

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
        return $this->status === self::STATUS_SUCCESS
            || ($this->status === self::STATUS_FAILED && $this->provider_status !== self::PROVIDER_DECLINED);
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
