<?php

namespace App\Models;

use App\Models\Concerns\TracksActivity;
use App\Services\CatalogueCache;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class RoomCategory extends Model
{
    use TracksActivity;

    /** Attributs notes au journal d'activite. */
    protected const LOGGED_ATTRIBUTES = [
        'label',
        'short_description',
        'full_description',
        'price_per_night',
        'deposit_per_day',
        'is_blocked',
        'images',
        'videos',
    ];

    protected $fillable = [
        'type',
        'slug',
        'label',
        'rank_label',
        'short_description',
        'full_description',
        'price_per_night',
        'deposit_per_day',
        'is_blocked',
        'images',
        'videos',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => app(CatalogueCache::class)->oublierCategories());
        static::deleted(fn () => app(CatalogueCache::class)->oublierCategories());
    }

    protected function casts(): array
    {
        return [
            'is_blocked' => 'boolean',
            'images' => 'array',
            'videos' => 'array',
        ];
    }

    public const TYPES = ['vip', 'deux_chambres', 'une_chambre'];

    public static function findBySlugOrType(string $value): ?self
    {
        return self::where('slug', $value)->orWhere('type', $value)->first();
    }

    public function rooms(): Builder
    {
        return Room::query()->where('type', $this->type);
    }

    public function availableRoomForDates(
        string $checkIn,
        string $checkOut,
        ?int $preferredRoomId = null,
        ?int $excludeReservationId = null
    ): ?Room {
        if ($this->is_blocked) {
            return null;
        }

        $query = $this->rooms()->bookable();

        if ($preferredRoomId) {
            $preferredRoom = (clone $query)->where('id', $preferredRoomId)->first();

            if (! $preferredRoom) {
                return null;
            }

            return $preferredRoom->isAvailableForDates($checkIn, $checkOut, $excludeReservationId)
                ? $preferredRoom
                : null;
        }

        return $query->get()->first(
            fn (Room $room) => $room->isAvailableForDates($checkIn, $checkOut, $excludeReservationId)
        );
    }

    public function isAvailableForDates(string $checkIn, string $checkOut): bool
    {
        return $this->availableRoomForDates($checkIn, $checkOut) !== null;
    }
}
