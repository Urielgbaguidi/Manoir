<?php

namespace App\Services;

use App\Models\Review;
use App\Models\Room;
use App\Models\RoomCategory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Catalogue public garde en cache : categories, appartements et avis.
 *
 * L'occupation n'y figure jamais : une disponibilite se lit toujours en base.
 * Les modeles vident ce cache a chaque modification ; la duree limitee couvre
 * une donnee changee directement en base.
 */
class CatalogueCache
{
    private const CLE_CATEGORIES = 'catalogue:categories';

    private const DUREE = 600;

    /** Nombre maximal d'avis renvoyes pour un appartement. */
    private const LIMITE_AVIS = 50;

    /**
     * Categories et leurs appartements visibles du public.
     *
     * @return array<int, array<string, mixed>>
     */
    public function categories(): array
    {
        return Cache::remember(self::CLE_CATEGORIES, self::DUREE, fn (): array => RoomCategory::orderBy('id')
            ->get()
            ->map(fn (RoomCategory $category): array => [
                ...$category->toArray(),
                'units' => $this->appartementsVisibles($category),
            ])
            ->all());
    }

    /**
     * Avis visibles d'un appartement, avec la note moyenne.
     *
     * @return array{average: float, count: int, reviews: array<int, array<string, mixed>>}
     */
    public function avis(Room $room): array
    {
        return Cache::remember($this->cleAvis($room->id), self::DUREE, function () use ($room): array {
            $visible = $room->reviews()->visible();

            return [
                'average' => round((float) (clone $visible)->avg('rating'), 1),
                'count' => (clone $visible)->count(),
                'reviews' => (clone $visible)
                    ->with(['user:id,name', 'reservation:id,check_out'])
                    ->latest()
                    ->limit(self::LIMITE_AVIS)
                    ->get()
                    ->map(fn (Review $review): array => $review->toPublicArray())
                    ->all(),
            ];
        });
    }

    /** Apres la transaction : sinon un visiteur remettrait l'ancien etat en cache. */
    public function oublierCategories(): void
    {
        DB::afterCommit(fn () => Cache::forget(self::CLE_CATEGORIES));
    }

    public function oublierAvis(int $roomId): void
    {
        DB::afterCommit(fn () => Cache::forget($this->cleAvis($roomId)));
    }

    private function cleAvis(int $roomId): string
    {
        return "catalogue:avis:{$roomId}";
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function appartementsVisibles(RoomCategory $category): array
    {
        $query = $category->rooms()
            ->orderBy('apartment_number')
            ->orderBy('id');

        if ($category->type === 'vip') {
            $query->where(function ($query) {
                $query->whereIn('slug', ['appartement-vip-1', 'appartement-vip-2', 'vip-3', 'vip-7'])
                    ->orWhereIn('apartment_number', [3, 7]);
            });
        } else {
            $query->where('status', 'available');
        }

        return $query->get()->toArray();
    }
}
