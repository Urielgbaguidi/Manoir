<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reservation extends Model
{
    protected $fillable = [
        'user_id',
        'room_id',
        'category_type',
        'check_in',
        'check_out',
        'guests',
        'total_price',
        'deposit_daily_rate',
        'deposit_amount',
        'stay_amount',
        'cancellation_consumed_days',
        'cancellation_retained_amount',
        'cancellation_refund_amount',
        'status',
        'admin_notes',
        'special_requests',
        'approved_at',
        'payment_deadline',
        'paid_at',
        'stay_paid_at',
        'cancelled_at',
        'refunded_at',
        'released_at',
        'released_by_admin_id',
        'release_notes',
        'deposit_invoice_number',
        'stay_invoice_number',
        'cancellation_document_number',
        'deposit_invoice_downloaded',
        'stay_invoice_downloaded',
        'extension_status',
        'extension_previous_check_out',
        'extension_requested_check_out',
        'extension_requested_at',
        'extension_processed_at',
        'extension_admin_notes',
    ];

    protected function casts(): array
    {
        return [
            // 'date:Y-m-d' et non 'date' : sans format explicite, Laravel
            // serialise une date en horodatage UTC. Une arrivee le 24 aout a
            // Cotonou sortait en '2026-08-23T23:00:00Z', que le navigateur
            // pouvait afficher au 23.
            'check_in' => 'date:Y-m-d',
            'check_out' => 'date:Y-m-d',
            'approved_at' => 'datetime',
            'payment_deadline' => 'datetime',
            'paid_at' => 'datetime',
            'stay_paid_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'refunded_at' => 'datetime',
            'released_at' => 'datetime',
            'deposit_invoice_downloaded' => 'boolean',
            'stay_invoice_downloaded' => 'boolean',
            'extension_previous_check_out' => 'date:Y-m-d',
            'extension_requested_check_out' => 'date:Y-m-d',
            'extension_requested_at' => 'datetime',
            'extension_processed_at' => 'datetime',
            'google_synced_at' => 'datetime',
            'client_hidden_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function releasedByAdmin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by_admin_id');
    }

    public function notifications(): HasMany
    {
        return $this->hasMany(Notification::class);
    }

    public function extensions(): HasMany
    {
        return $this->hasMany(StayExtension::class)->latest();
    }

    public function vouchers(): HasMany
    {
        return $this->hasMany(StayVoucher::class)->orderBy('issued_at');
    }

    /**
     * Montant restant a payer pour le sejour initial (hors prolongations).
     *
     * Paiement integral apres validation : tout le sejour, moins ce qui a pu
     * etre deja encaisse (acompte d'une ancienne reservation).
     */
    public function amountDue(): int
    {
        $alreadyPaid = (int) $this->payments()
            ->where('status', Payment::STATUS_SUCCESS)
            ->whereNull('stay_extension_id')
            ->sum('amount');

        return max(0, (int) $this->stay_amount - $alreadyPaid);
    }

    /**
     * La demande a ete validee par l'administration et le paiement est ouvert.
     */
    public function isAwaitingPayment(): bool
    {
        return $this->status === 'VALIDEE_PAIEMENT_REQUIS' && ! $this->isExpired();
    }

    public function isExpired(): bool
    {
        if ($this->status !== 'VALIDEE_PAIEMENT_REQUIS') {
            return false;
        }

        $paymentDeadlinePassed = $this->payment_deadline && now()->greaterThanOrEqualTo($this->payment_deadline);

        // Une arrivee le jour meme reste valable : un appartement libre ce soir
        // doit pouvoir se louer ce soir. Seule une date d'arrivee DEPASSEE
        // condamne la demande.
        $arrivalDatePassed = $this->check_in->copy()->startOfDay()->lessThan(now()->startOfDay());

        return $paymentDeadlinePassed || $arrivalDatePassed;
    }

    public function expireIfPaymentDeadlinePassed(): bool
    {
        if (! $this->isExpired()) {
            return false;
        }

        $hasPaymentInProgress = $this->payments()
            ->where('status', Payment::STATUS_PENDING)
            ->where('created_at', '>', now()->subMinutes(30))
            ->exists();

        if ($hasPaymentInProgress) {
            return false;
        }

        return $this->update(['status' => 'EXPIREE']);
    }

    public static function expireOverduePaymentRequests(?int $userId = null): int
    {
        $query = self::query()
            ->where('status', 'VALIDEE_PAIEMENT_REQUIS')
            ->where(function ($query) {
                $query->where('payment_deadline', '<=', now())
                    ->orWhereDate('check_in', '<', now()->toDateString());
            })
            // Un paiement lance juste avant l'echeance (validation Mobile
            // Money en cours) ne doit pas voir sa reservation expirer sous lui.
            ->whereDoesntHave('payments', fn ($payments) => $payments
                ->where('status', Payment::STATUS_PENDING)
                ->where('created_at', '>', now()->subMinutes(30)));

        if ($userId) {
            $query->where('user_id', $userId);
        }

        return $query->update(['status' => 'EXPIREE']);
    }

    /**
     * Reference affichee aux clients et a l'administration : « MN » suivi du
     * jour, du mois et de l'annee (2 chiffres) de la demande. Ex. MN121126.
     */
    public function reference(): string
    {
        return 'MN'.$this->created_at->format('dmy');
    }

    /**
     * Cloture automatique des sejours payes dont la date de depart est
     * arrivee : l'appartement redevient libre sans action de l'administration.
     *
     * Meme regle que le calcul d'occupation : un sejour occupe l'appartement
     * du jour d'arrivee jusqu'a la veille du depart.
     */
    public static function completeFinishedStays(?int $userId = null): int
    {
        $query = self::query()
            ->whereIn('status', ['SEJOUR_PAYE', 'CONFIRMEE'])
            ->whereDate('check_out', '<=', now()->toDateString());

        if ($userId) {
            $query->where('user_id', $userId);
        }

        return $query->update([
            'status' => 'LIBEREE',
            'released_at' => now(),
            'released_by_admin_id' => null,
        ]);
    }

    /**
     * Mise a jour des statuts dependant du temps (delais de paiement depasses,
     * sejours termines). Appelee avant chaque lecture, en plus de la tache
     * planifiee, pour que l'affichage soit juste meme sans planificateur.
     */
    public static function refreshTimeBasedStatuses(?int $userId = null): void
    {
        self::expireOverduePaymentRequests($userId);
        self::completeFinishedStays($userId);
    }

    /**
     * Solde restant apres l'acompte.
     *
     * L'acompte se deduit du sejour : le client verse d'abord un pourcentage,
     * puis ce solde. Les deux additionnes font le prix du sejour, jamais plus.
     */
    public function balanceAmount(): int
    {
        return max(0, (int) $this->stay_amount - (int) $this->deposit_amount);
    }

    /**
     * Part du sejour representee par l'acompte, pour l'affichage (« 30 % »).
     */
    public function depositPercentage(): int
    {
        $sejour = (int) $this->stay_amount;

        if ($sejour <= 0) {
            return 0;
        }

        return (int) round(((int) $this->deposit_amount / $sejour) * 100);
    }

    /**
     * Statuts pour lesquels le client n'a plus rien a faire ni a attendre.
     *
     * @var array<int, string>
     */
    public const STATUTS_TERMINES = [
        'REFUSEE',
        'EXPIREE',
        'SEJOUR_PAYE',
        'ANNULEE',
        'REMBOURSEE',
        'LIBEREE',
    ];

    /**
     * Le client peut-il retirer cette reservation de son historique ?
     *
     * Une reservation encore vivante ne doit jamais pouvoir etre masquee : le
     * client perdrait l'acces a son paiement ou a son sejour a venir. Un sejour
     * paye ne se masque donc qu'une fois le depart passe.
     */
    public function peutEtreMasquee(): bool
    {
        if (! in_array($this->status, self::STATUTS_TERMINES, true)) {
            return false;
        }

        if ($this->status === 'SEJOUR_PAYE') {
            return $this->check_out->copy()->startOfDay()->lessThan(now()->startOfDay());
        }

        return true;
    }

    public function nightsCount(): int
    {
        return max(1, $this->check_in->diffInDays($this->check_out));
    }

    /**
     * Raison pour laquelle une prolongation est impossible, ou null si elle
     * est permise. Regles :
     *  1. le client occupe deja l'appartement (sejour paye, arrivee passee) ;
     *  2. au moins une journee du sejour est deja passee ;
     *  3. le sejour n'est pas termine ;
     *  4. aucune autre prolongation n'est en cours de traitement.
     */
    public function stayExtensionRefusal(): ?string
    {
        if (! in_array($this->status, ['CONFIRMEE', 'SEJOUR_PAYE'], true) || ! $this->room_id) {
            return 'Seul un sejour paye peut etre prolonge.';
        }

        $today = now()->startOfDay();

        if ($today->lessThan($this->check_in->copy()->addDay()->startOfDay())) {
            return 'Une prolongation n\'est possible qu\'apres au moins une journee passee dans l\'appartement.';
        }

        if ($today->greaterThan($this->check_out->copy()->startOfDay())) {
            return 'Ce sejour est termine : il ne peut plus etre prolonge.';
        }

        $hasOpenExtension = $this->extensions()
            ->whereIn('status', StayExtension::OPEN_STATUSES)
            ->where(function ($query) {
                $query->where('status', StayExtension::STATUS_PENDING)
                    ->orWhereNull('payment_deadline')
                    ->orWhere('payment_deadline', '>', now());
            })
            ->exists();

        if ($hasOpenExtension) {
            return 'Une demande de prolongation est deja en cours pour ce sejour.';
        }

        return null;
    }

    public function canRequestStayExtension(): bool
    {
        return $this->stayExtensionRefusal() === null;
    }
}
