<?php

namespace App\Models;

use App\Models\Concerns\TracksActivity;
use App\Services\CatalogueCache;
use Database\Factories\ReviewFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Avis d'un client sur l'appartement ou il a sejourne : une note de 1 a 5
 * etoiles et un commentaire. Un seul avis par sejour.
 *
 * @property int $rating
 * @property string $comment
 * @property Carbon|null $hidden_at
 */
class Review extends Model
{
    /** @use HasFactory<ReviewFactory> */
    use HasFactory, TracksActivity;

    /** Attributs notes au journal d'activite. */
    protected const LOGGED_ATTRIBUTES = [
        'rating',
        'comment',
        'hidden_at',
    ];

    public const MIN_RATING = 1;

    public const MAX_RATING = 5;

    protected $fillable = [
        'reservation_id',
        'user_id',
        'room_id',
        'rating',
        'comment',
        'hidden_at',
    ];

    protected static function booted(): void
    {
        static::saved(fn (Review $review) => app(CatalogueCache::class)->oublierAvis($review->room_id));
        static::deleted(fn (Review $review) => app(CatalogueCache::class)->oublierAvis($review->room_id));
    }

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'hidden_at' => 'datetime',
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

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    /**
     * Avis affiches sur le site (non masques par l'administration).
     *
     * @param  Builder<Review>  $query
     */
    public function scopeVisible(Builder $query): void
    {
        $query->whereNull('hidden_at');
    }

    /**
     * Nom public de l'auteur : prenom et initiale du nom (« Awa K. »). Le nom
     * complet du client n'est jamais publie.
     */
    public function authorName(): string
    {
        $parts = preg_split('/\s+/', trim((string) $this->user?->name)) ?: [];
        $firstName = $parts[0] ?? '';

        if ($firstName === '') {
            return 'Client du Manoir';
        }

        $initial = isset($parts[1]) ? ' '.mb_strtoupper(mb_substr($parts[1], 0, 1)).'.' : '';

        return mb_convert_case($firstName, MB_CASE_TITLE).$initial;
    }

    /**
     * Forme publique de l'avis (page de l'appartement).
     *
     * @return array{id: int, rating: int, comment: string, author: string, country: string|null, stayed_on: string|null, created_at: string|null}
     */
    public function toPublicArray(): array
    {
        return [
            'id' => $this->id,
            'rating' => $this->rating,
            'comment' => $this->comment,
            'author' => $this->authorName(),
            'country' => $this->user?->country,
            'stayed_on' => $this->reservation?->check_out?->toDateString(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
