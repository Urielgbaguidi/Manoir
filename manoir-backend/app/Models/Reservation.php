<?php

namespace App\Models;

use App\Models\Concerns\AwaitsPayment;
use App\Models\Concerns\TracksActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class Reservation extends Model
{
    use AwaitsPayment, TracksActivity;

    /** Attributs notes au journal d'activite. */
    protected const LOGGED_ATTRIBUTES = [
        'room_id',
        'check_in',
        'check_out',
        'guests',
        'stay_amount',
        'status',
        'admin_notes',
        'special_requests',
        'cancellation_reason',
    ];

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

    /**
     * Facture du sejour. Une prolongation payee la met a jour (montant cumule,
     * une ligne par prolongation) au lieu d'en emettre une nouvelle.
     */
    public function stayVoucher(): HasOne
    {
        return $this->hasOne(StayVoucher::class)->whereNull('stay_extension_id');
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

    /** Sejour paye deja commence (des le jour de l'arrivee). */
    public function isStayUnderway(): bool
    {
        return $this->status === 'SEJOUR_PAYE'
            && $this->check_in->copy()->startOfDay()->lessThanOrEqualTo(now()->startOfDay());
    }

    /** Annule par le client alors que son sejour paye avait commence. */
    public function wasCancelledDuringStay(): bool
    {
        return $this->cancelled_at !== null
            && $this->wasPaid()
            && $this->check_in->copy()->startOfDay()->lessThanOrEqualTo($this->cancelled_at->copy()->startOfDay());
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
    public const ACTIVE_STATUSES = ['EN_ATTENTE', 'VALIDEE_PAIEMENT_REQUIS', 'PAIEMENT_EN_COURS', 'CONFIRMEE', 'SEJOUR_PAYE'];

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
            'PAIEMENT_EN_COURS' => "Un paiement est en cours pour cet appartement ({$this->reference()}, {$period}). Attendez sa confirmation dans votre espace client.",
            default => "Vous avez déjà un séjour réservé dans cet appartement ({$this->reference()}, {$period}). Vous pourrez en réserver un nouveau après ce séjour ; pour rester plus longtemps, demandez une prolongation depuis votre espace client.",
        };
    }

    /**
     * Le client peut-il donner ou modifier son avis maintenant ? Il le donne
     * des l'arrivee, pendant le sejour ou apres le depart (statut LIBEREE). Une
     * fois donne, l'avis ne se modifie que pendant le sejour.
     */
    public function canBeReviewed(): bool
    {
        if ($this->room_id === null) {
            return false;
        }

        if ($this->isStayUnderway()) {
            return true;
        }

        return $this->status === 'LIBEREE'
            && $this->check_in->copy()->startOfDay()->lessThanOrEqualTo(now()->startOfDay())
            && $this->review === null;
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

    /** Delai depasse sans qu'aucun paiement ne soit en cours. */
    public function isExpired(): bool
    {
        return $this->status === self::STATUS_AWAITING_PAYMENT && $this->paymentDeadlinePassed();
    }

    public function paymentDeadlinePassed(): bool
    {
        // Une arrivee le jour meme reste valable : un appartement libre ce soir
        // doit pouvoir se louer ce soir. Seule une date d'arrivee DEPASSEE
        // condamne la demande.
        return ($this->payment_deadline !== null && now()->greaterThanOrEqualTo($this->payment_deadline))
            || $this->check_in->copy()->startOfDay()->lessThan(now()->startOfDay());
    }

    /**
     * @param  Builder<Reservation>  $query
     */
    public function scopePaymentDeadlinePassed(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('payment_deadline', '<=', now())
            ->orWhereDate('check_in', '<', now()->toDateString()));
    }

    public function expireIfPaymentDeadlinePassed(): bool
    {
        return $this->isExpired() && $this->markExpired();
    }

    public static function expireOverduePaymentRequests(?int $userId = null): int
    {
        return self::expireOverdueIn(
            self::query()->when($userId, fn (Builder $query) => $query->where('user_id', $userId))
        );
    }

    /**
     * Reservations qui retiennent leur appartement : sejour paye, paiement en
     * cours, ou paiement attendu dont l'heure limite n'est pas passee.
     *
     * @param  Builder<Reservation>  $query
     */
    public function scopeHoldingRoom(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->whereIn('status', ['CONFIRMEE', 'SEJOUR_PAYE'])
            ->orWhere(fn (Builder $query) => $query->holdingForPayment()));
    }

    /**
     * L'argent recu confirme-t-il ce sejour ? A appeler sous verrou (appartement
     * puis reservation).
     */
    public function acceptsReceivedPayment(?Room $room): bool
    {
        return $this->status === 'CONFIRMEE'
            || $this->paymentIsOnTime()
            || ($this->paymentJustMissedDeadline()
                && $room?->isAvailableForDates($this->check_in->toDateString(), $this->check_out->toDateString(), $this->id) === true);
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

        return DB::transaction(fn (): int => $query->update([
            'status' => 'LIBEREE',
            'released_at' => now(),
            'released_by_admin_id' => null,
        ]), attempts: 3);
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

    /**
     * Depart du sejour d'origine : une prolongation payee repousse `check_out`,
     * alors que le premier recu ne couvre que les nuits qu'il a reglees.
     */
    public function initialCheckOut(): Carbon
    {
        $firstPaidExtension = $this->extensions()
            ->reorder('previous_check_out')
            ->where('status', StayExtension::STATUS_PAID)
            ->first();

        return $firstPaidExtension->previous_check_out ?? $this->check_out;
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
            ->when($except, fn ($query) => $query->whereKeyNot($except->id))
            ->where(function ($query) {
                $query->where('status', StayExtension::STATUS_PENDING)
                    ->orWhere(fn ($query) => $query->holdingForPayment());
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

    protected function lockParent(): void
    {
        Room::whereKey($this->room_id)->lockForUpdate()->first();
    }
}
