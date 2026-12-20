<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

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
        'cancellation_reason',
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

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    /**
     * De l'argent a-t-il ete encaisse pour cette reservation ? Reste vrai
     * apres une annulation : c'est ce qui appelle un remboursement.
     */
    public function wasPaid(): bool
    {
        return $this->stay_paid_at !== null
            || $this->paid_at !== null
            || (int) $this->cancellation_refund_amount > 0;
    }

    /**
     * Message du client apres l'annulation. Aucun montant ni delai n'est
     * promis pour un sejour paye : l'equipe gere la suite hors du site.
     */
    public function cancellationNotice(): string
    {
        $refund = (int) $this->cancellation_refund_amount;

        return match (true) {
            $refund > 0 => "Votre réservation {$this->reference()} est annulée. Le remboursement prévu est de ".number_format($refund, 0, ',', ' ').' FCFA.',
            $this->wasPaid() => "Votre réservation {$this->reference()} est annulée. Votre motif a été transmis à l’équipe du Manoir, qui vous contactera pour la suite.",
            default => "Votre réservation {$this->reference()} est annulée. Aucun paiement n’avait été effectué.",
        };
    }

    /**
     * Reservations encore vivantes : demande en attente, validee en attente
     * de paiement, ou sejour confirme / paye pas encore termine (un sejour
     * termine passe a LIBEREE le jour du depart).
     *
     * @var array<int, string>
     */
    public const ACTIVE_STATUSES = ['EN_ATTENTE', 'VALIDEE_PAIEMENT_REQUIS', 'CONFIRMEE', 'SEJOUR_PAYE'];

    /**
     * Reservation encore vivante du client sur cet appartement, s'il en a une.
     * Un client ne peut pas cumuler deux demandes ou sejours sur le meme
     * appartement : il gere celle qu'il a (paiement, annulation, prolongation).
     */
    public static function activeForUserAndRoom(int $userId, int $roomId): ?self
    {
        return self::query()
            ->where('user_id', $userId)
            ->where('room_id', $roomId)
            ->whereIn('status', self::ACTIVE_STATUSES)
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * Pourquoi le client ne peut pas faire une nouvelle demande sur cet
     * appartement, au vu de sa reservation en cours.
     */
    public function duplicateRequestMessage(): string
    {
        $period = 'du '.$this->check_in->format('d/m/y').' au '.$this->check_out->format('d/m/y');

        return match ($this->status) {
            'EN_ATTENTE' => "Vous avez déjà une demande en attente pour cet appartement ({$this->reference()}, {$period}). Attendez la réponse de l'équipe, ou annulez-la depuis votre espace client avant d'en faire une nouvelle.",
            'VALIDEE_PAIEMENT_REQUIS' => "Votre demande pour cet appartement ({$this->reference()}, {$period}) est déjà validée : il ne vous reste qu'à la payer depuis votre espace client.",
            default => "Vous avez déjà un séjour réservé dans cet appartement ({$this->reference()}, {$period}). Vous pourrez en réserver un nouveau après ce séjour ; pour rester plus longtemps, demandez une prolongation depuis votre espace client.",
        };
    }

    /**
     * Le client peut-il donner (ou modifier) son avis sur ce sejour ? Seul un
     * sejour reellement effectue compte : paye, arrivee passee et depart
     * atteint (statut LIBEREE, pose automatiquement le jour du depart).
     */
    public function canBeReviewed(): bool
    {
        return $this->status === 'LIBEREE'
            && $this->room_id !== null
            && $this->check_in->copy()->startOfDay()->lessThanOrEqualTo(now()->startOfDay());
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

        if (self::query()->whereKey($this->getKey())->paymentOverdue()->doesntExist()) {
            // Payee entre-temps, ou paiement envoye encore en cours de confirmation.
            $this->refresh();

            return false;
        }

        return $this->markExpired();
    }

    /**
     * Fait expirer la reservation si elle attend toujours son paiement. Le
     * statut est reverifie par la requete elle-meme : un paiement confirme
     * depuis la lecture de la reservation n'est jamais ecrase.
     */
    public function markExpired(): bool
    {
        $expired = self::query()
            ->whereKey($this->getKey())
            ->where('status', 'VALIDEE_PAIEMENT_REQUIS')
            ->update(['status' => 'EXPIREE']) === 1;

        $this->refresh();

        return $expired;
    }

    /**
     * Reservations validees dont le delai de paiement est depasse. Ouvrir la
     * fenetre de paiement ne prolonge rien ; seul un paiement deja envoye laisse
     * quelques minutes au prestataire pour le confirmer.
     *
     * @param  Builder<Reservation>  $query
     */
    public function scopePaymentOverdue(Builder $query): void
    {
        $query->where('status', 'VALIDEE_PAIEMENT_REQUIS')
            ->where(fn (Builder $query) => $query
                ->where('payment_deadline', '<=', now())
                ->orWhereDate('check_in', '<', now()->toDateString()))
            ->where(fn (Builder $query) => $query
                ->whereNull('payment_deadline')
                ->orWhere('payment_deadline', '<=', Payment::confirmationCutoff())
                ->orWhereDoesntHave('payments', fn ($payments) => $payments->submitted()));
    }

    /**
     * Un paiement confirme maintenant par le prestataire vaut-il encore ? Oui
     * avant l'heure limite. Juste apres, seulement s'il a pu etre envoye a temps
     * et si l'appartement n'a pas ete reloue. A appeler sous verrou.
     */
    public function acceptsReceivedPayment(?Room $room): bool
    {
        if ($this->status === 'CONFIRMEE'
            || ($this->status === 'VALIDEE_PAIEMENT_REQUIS' && ! $this->isExpired())) {
            return true;
        }

        return in_array($this->status, ['VALIDEE_PAIEMENT_REQUIS', 'EXPIREE'], true)
            && $this->payment_deadline?->greaterThan(Payment::confirmationCutoff()) === true
            && $room?->isAvailableForDates($this->check_in->toDateString(), $this->check_out->toDateString(), $this->id) === true;
    }

    public static function expireOverduePaymentRequests(?int $userId = null): int
    {
        $query = self::query()->paymentOverdue();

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
     * Recherche libre de l'administration : client, appartement ou reference
     * « MN121126 » (jour de la demande).
     *
     * @param  Builder<Reservation>  $query
     * @param  string  $term  recherche deja echappee pour LIKE
     */
    public function scopeMatchingSearch(Builder $query, string $search, string $term): void
    {
        $isReference = preg_match('/^MN\s*(\d{2})(\d{2})(\d{2})$/i', $search, $match)
            && checkdate((int) $match[2], (int) $match[1], 2000 + (int) $match[3]);
        $day = $isReference ? "20{$match[3]}-{$match[2]}-{$match[1]}" : null;

        $query->where(fn (Builder $query) => $query
            ->whereHas('user', fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term))
            ->orWhereHas('room', fn ($q) => $q->where('name', 'like', $term)->orWhere('apartment_number', 'like', $term))
            ->when($day, fn ($q) => $q->orWhereDate('reservations.created_at', $day)));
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
    public function stayExtensionRefusal(?StayExtension $except = null): ?string
    {
        if (! in_array($this->status, ['CONFIRMEE', 'SEJOUR_PAYE'], true) || ! $this->room_id) {
            return 'Seul un séjour payé peut être prolongé.';
        }

        $today = now()->startOfDay();

        if ($today->lessThan($this->check_in->copy()->addDay()->startOfDay())) {
            return 'Une prolongation n\'est possible qu\'après au moins une journée passée dans l\'appartement.';
        }

        if ($today->greaterThan($this->check_out->copy()->startOfDay())) {
            return 'Ce séjour est terminé : il ne peut plus être prolongé.';
        }

        $hasOpenExtension = $this->extensions()
            ->whereIn('status', StayExtension::OPEN_STATUSES)
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->where(function ($query) {
                $query->where('status', StayExtension::STATUS_PENDING)
                    ->orWhereNull('payment_deadline')
                    ->orWhere('payment_deadline', '>', now());
            })
            ->exists();

        if ($hasOpenExtension) {
            return 'Une demande de prolongation est déjà en cours pour ce séjour.';
        }

        // Une prolongation payee compte comme un nouveau sejour : la suivante
        // se demande au plus tot le lendemain.
        $extendedToday = $this->extensions()
            ->where('status', StayExtension::STATUS_PAID)
            ->whereDate('paid_at', $today->toDateString())
            ->exists();

        if ($extendedToday) {
            return 'Votre séjour vient d\'être prolongé. Vous pourrez demander une nouvelle prolongation à partir du '.$today->copy()->addDay()->format('d/m/Y').'.';
        }

        return null;
    }

    public function canRequestStayExtension(): bool
    {
        return $this->stayExtensionRefusal() === null;
    }
}
