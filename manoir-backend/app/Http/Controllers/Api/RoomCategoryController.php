<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomCategory;
use App\Services\CatalogueCache;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RoomCategoryController extends Controller
{
    /** Nombre maximal de creneaux plus courts proposes. */
    private const MAX_SHORTER_STAYS = 4;

    public function __construct(private CatalogueCache $catalogue) {}

    public function index(): JsonResponse
    {
        return response()->json($this->withAvailability($this->catalogue->categories()));
    }

    public function show(string $category): JsonResponse
    {
        $found = collect($this->catalogue->categories())
            ->first(fn (array $item): bool => in_array($category, [$item['slug'], $item['type']], true));

        if (! $found) {
            return response()->json(['message' => 'Catégorie introuvable.'], 404);
        }

        return response()->json($this->withAvailability([$found])[0]);
    }

    public function checkAvailability(Request $request, string $category): JsonResponse
    {
        $request->validate([
            'check_in' => 'required|date|after_or_equal:today',
            'check_out' => 'required|date|after:check_in',
            'room_id' => 'nullable|integer|exists:rooms,id',
        ]);

        $roomCategory = RoomCategory::findBySlugOrType($category);

        if (! $roomCategory) {
            return response()->json(['message' => 'Catégorie introuvable.'], 404);
        }

        $nights = max(1, Carbon::parse($request->check_in)->diffInDays(Carbon::parse($request->check_out)));
        $demande = $request->integer('room_id') ?: null;
        $room = $roomCategory->availableRoomForDates(
            $request->check_in,
            $request->check_out,
            $demande
        );

        // Meme quand d'autres appartements sont libres sur les dates voulues,
        // celui que le client consulte doit dire quand IL se libere : sinon sa
        // seule issue est d'en changer, alors qu'il tient peut-etre a celui-la.
        $ownWindow = null;
        if ($room === null && $demande) {
            $ownWindow = Room::find($demande)?->longestFreeWindow($request->check_in, $request->check_out);
        }
        $pricePerNight = $room?->pricePerNight($roomCategory) ?? (int) $roomCategory->price_per_night;
        $depositPerDay = (int) ($room?->deposit ?: $roomCategory->deposit_per_day);

        // Rien de plus decourageant qu'un « aucun appartement disponible » sans
        // suite : quand la demande echoue, on liste ce qui reste libre sur ces
        // memes dates, toutes categories confondues.
        $alternatives = $room === null
            ? $this->freeRooms($request->check_in, $request->check_out, (int) $nights)
            : [];

        // Si rien n'est libre sur toute la duree, on propose des sejours plus
        // courts a l'interieur de la periode.
        $suggestions = $room === null && $alternatives === []
            ? $this->shorterStays($request->check_in, $request->check_out, $demande)
            : [];

        return response()->json([
            'available' => $room !== null,
            'price' => $pricePerNight * $nights,
            'deposit_per_day' => $depositPerDay,
            'available_room' => $room,
            'own_window' => $ownWindow,
            'alternatives' => $alternatives,
            'suggestions' => $suggestions,
        ]);
    }

    /**
     * Appartements libres sur toute la periode, toutes categories confondues.
     *
     * @return array<int, array<string, mixed>>
     */
    private function freeRooms(string $checkIn, string $checkOut, int $nights): array
    {
        $categories = RoomCategory::all()->keyBy('type');

        return Room::query()
            ->bookable()
            ->get()
            ->filter(fn (Room $room) => $room->isAvailableForDates($checkIn, $checkOut))
            ->map(function (Room $room) use ($categories, $nights): array {
                $category = $categories->get($room->type);
                $pricePerNight = $room->pricePerNight($category);

                return [
                    'id' => $room->id,
                    'slug' => $room->slug,
                    'apartment_number' => $room->apartment_number,
                    'type' => $room->type,
                    'category_label' => $category?->label,
                    'category_slug' => $category?->slug,
                    'price_per_night' => $pricePerNight,
                    'price' => $pricePerNight * $nights,
                    'image' => $room->images[0] ?? null,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Plus longs creneaux libres a l'interieur de la periode : le client sait
     * alors quoi raccourcir, au lieu de chercher a l'aveugle.
     *
     * @param  int|null  $exceptRoomId  appartement consulte, deja annonce par `own_window`
     * @return array<int, array<string, mixed>>
     */
    private function shorterStays(string $checkIn, string $checkOut, ?int $exceptRoomId = null): array
    {
        $categories = RoomCategory::all()->keyBy('type');

        return Room::query()
            ->bookable()
            ->when($exceptRoomId, fn ($query) => $query->whereKeyNot($exceptRoomId))
            ->get()
            ->map(function (Room $room) use ($checkIn, $checkOut, $categories): ?array {
                $window = $room->longestFreeWindow($checkIn, $checkOut);

                if ($window === null) {
                    return null;
                }

                $category = $categories->get($room->type);

                return [
                    'id' => $room->id,
                    'slug' => $room->slug,
                    'apartment_number' => $room->apartment_number,
                    'category_label' => $category?->label,
                    'category_slug' => $category?->slug,
                    'price_per_night' => $room->pricePerNight($category),
                    'starts_on' => $window['starts_on'],
                    'ends_on' => $window['ends_on'],
                    'nights' => $window['nights'],
                ];
            })
            ->filter()
            // Le plus long creneau en premier : c'est le plus proche de ce que
            // le client voulait.
            ->sortByDesc('nights')
            ->take(self::MAX_SHORTER_STAYS)
            ->values()
            ->all();
    }

    /**
     * Ajoute a chaque appartement son etat d'occupation, lu en base : le client
     * voit immediatement, sur la carte, s'il est libre ou pris et jusqu'a quand.
     *
     * @param  array<int, array<string, mixed>>  $categories
     * @return array<int, array<string, mixed>>
     */
    private function withAvailability(array $categories): array
    {
        $statuses = collect($categories)->pluck('units')->collapse()->pluck('status', 'id')->all();
        $availability = Room::availabilitySummaries($statuses);

        return array_map(fn (array $category): array => [
            ...$category,
            'units' => array_map(
                fn (array $unit): array => [...$unit, 'availability' => $availability[$unit['id']]],
                $category['units']
            ),
        ], $categories);
    }
}
