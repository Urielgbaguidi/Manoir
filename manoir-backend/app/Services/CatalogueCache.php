<?php

namespace App\Services;

use App\Models\Review;
use App\Models\Room;
use App\Models\RoomCategory;
use Illuminate\Database\Eloquent\Builder;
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
            ->map(function (RoomCategory $category): array {
                $units = $this->appartementsVisibles($category);

                return [
                    ...$category->toArray(),
                    'units' => array_map($this->avecNote(...), $units),
                    'score' => $this->note(
                        (int) array_sum(array_column($units, 'reviews_sum_rating')),
                        (int) array_sum(array_column($units, 'reviews_count')),
                    ),
                ];
            })
            ->all());
    }

    /**
     * Avis visibles d'un appartement, avec la note moyenne et le nombre d'avis
     * pour chaque note, de la plus haute a la plus basse.
     *
     * @return array{average: float, count: int, distribution: array<int, array{rating: int, count: int}>, reviews: array<int, array<string, mixed>>}
     */
    public function avis(Room $room): array
    {
        return Cache::remember($this->cleAvis($room->id), self::DUREE, function () use ($room): array {
            $visible = $room->reviews()->visible();
            $parNote = (clone $visible)->groupBy('rating')->selectRaw('rating, count(*) as total')->pluck('total', 'rating');
            $somme = $parNote->map(fn ($total, $rating): int => $rating * $total)->sum();

            return [
                ...($this->note($somme, (int) $parNote->sum()) ?? ['average' => 0.0, 'count' => 0]),
                'distribution' => array_map(
                    fn (int $rating): array => ['rating' => $rating, 'count' => (int) $parNote->get($rating, 0)],
                    range(Review::MAX_RATING, Review::MIN_RATING)
                ),
                'reviews' => (clone $visible)
                    ->with(['user:id,name,country', 'reservation:id,check_out'])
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
        DB::afterCommit(function () use ($roomId): void {
            Cache::forget($this->cleAvis($roomId));
            // Les cartes du catalogue affichent aussi la note.
            Cache::forget(self::CLE_CATEGORIES);
        });
    }

    private function cleAvis(int $roomId): string
    {
        return "catalogue:avis:{$roomId}";
    }

    /**
     * @param  array<string, mixed>  $unit
     * @return array<string, mixed>
     */
    private function avecNote(array $unit): array
    {
        $unit['score'] = $this->note((int) $unit['reviews_sum_rating'], $unit['reviews_count']);
        unset($unit['reviews_sum_rating'], $unit['reviews_count']);

        return $unit;
    }

    /**
     * Note moyenne sur 5, ou `null` sans aucun avis : jamais de zero affiche.
     *
     * @return array{average: float, count: int}|null
     */
    private function note(int $somme, int $nombre): ?array
    {
        return $nombre === 0 ? null : ['average' => round($somme / $nombre, 1), 'count' => $nombre];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function appartementsVisibles(RoomCategory $category): array
    {
        $visible = fn (Builder $query) => $query->visible();
        $query = $category->rooms()
            ->withCount(['reviews' => $visible])
            ->withSum(['reviews' => $visible], 'rating')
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
