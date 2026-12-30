<?php

namespace App\Models;

use App\Models\Concerns\AwaitsPayment;
use App\Models\Concerns\TracksActivity;
use Database\Factories\StayExtensionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * Demande de prolongation d'un sejour en cours.
 *
 * Cycle : EN_ATTENTE -> (admin) VALIDEE_PAIEMENT_REQUIS -> (paiement envoye)
 * PAIEMENT_EN_COURS -> (paiement confirme) PAYEE,
 * ou REFUSEE / EXPIREE / ANNULEE.
 *
 * @property Carbon $previous_check_out
 * @property Carbon $requested_check_out
 * @property Carbon|null $payment_deadline
 */
class StayExtension extends Model
{
    use AwaitsPayment, TracksActivity;

    /** @use HasFactory<StayExtensionFactory> */
    use HasFactory;

    /** Attributs notes au journal d'activite. */
    protected const LOGGED_ATTRIBUTES = [
        'requested_check_out',
        'nights',
        'amount',
        'status',
        'admin_notes',
    ];

    public const STATUS_PENDING = 'EN_ATTENTE';

    public const STATUS_PAID = 'PAYEE';

    public const STATUS_REJECTED = 'REFUSEE';

    /** Annulee par le client avant paiement. */
    public const STATUS_CANCELLED = 'ANNULEE';

    /** @var array<int, string> */
    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_AWAITING_PAYMENT,
        self::STATUS_PAYMENT_PROCESSING,
        self::STATUS_PAID,
        self::STATUS_REJECTED,
        self::STATUS_EXPIRED,
        self::STATUS_CANCELLED,
    ];

    /** Statuts qui empechent une nouvelle demande sur la meme reservation. */
    public const OPEN_STATUSES = [self::STATUS_PENDING, self::STATUS_AWAITING_PAYMENT, self::STATUS_PAYMENT_PROCESSING];

    protected $fillable = [
        'reservation_id',
        'user_id',
        'previous_check_out',
        'requested_check_out',
        'nights',
        'price_per_night',
        'amount',
        'status',
        'admin_notes',
        'approved_at',
        'processed_at',
        'payment_deadline',
        'paid_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_check_out' => 'date:Y-m-d',
            'requested_check_out' => 'date:Y-m-d',
            'nights' => 'integer',
            'price_per_night' => 'integer',
            'amount' => 'integer',
            'approved_at' => 'datetime',
            'processed_at' => 'datetime',
            'payment_deadline' => 'datetime',
            'paid_at' => 'datetime',
        ];
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function voucher(): HasOne
    {
        return $this->hasOne(StayVoucher::class);
    }

    public function paymentDeadlinePassed(): bool
    {
        return $this->payment_deadline !== null && now()->greaterThanOrEqualTo($this->payment_deadline);
    }

    /**
     * @param  Builder<StayExtension>  $query
     */
    public function scopePaymentDeadlinePassed(Builder $query): void
    {
        $query->where('payment_deadline', '<=', now());
    }

    /**
     * @return array<string, mixed>
     */
    protected static function expiredAttributes(): array
    {
        return ['status' => self::STATUS_EXPIRED, 'processed_at' => now()];
    }

    protected function lockParent(): void
    {
        Reservation::whereKey($this->reservation_id)->lockForUpdate()->first();
    }

    /**
     * Meme regle que Reservation::acceptsReceivedPayment(). A appeler sous verrou.
     */
    public function acceptsReceivedPayment(Reservation $reservation, ?Room $room): bool
    {
        if (! in_array($reservation->status, ['SEJOUR_PAYE', 'CONFIRMEE', 'LIBEREE'], true)) {
            return false;
        }

        return $this->paymentIsOnTime()
            || ($this->paymentJustMissedDeadline()
                && $room?->isAvailableForDates(
                    $this->previous_check_out->toDateString(),
                    $this->requested_check_out->toDateString(),
                    $reservation->id
                ) === true);
    }

    /** Delai de paiement depasse : les nuits retenues sont liberees. */
    public static function expireOverdue(): int
    {
        return self::expireOverdueIn(self::query());
    }
}
