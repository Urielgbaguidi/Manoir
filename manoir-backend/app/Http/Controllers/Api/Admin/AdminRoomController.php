<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AdminRoomController extends Controller
{
    public function index(): JsonResponse
    {
        // Meme etat d'occupation que celui montre au client (reservations et agenda Google).
        $rooms = Room::orderBy('type')->orderBy('apartment_number')->orderBy('name')->get();
        $availability = Room::availabilitySummaries($rooms->pluck('status', 'id')->all());
        $rooms->each(fn (Room $room) => $room->setAttribute('availability', $availability[$room->id]));

        return response()->json($rooms);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'required|string|max:255|unique:rooms,name',
            'description' => 'required|string',
            'max_occupants' => 'required|integer|min:1',
            'apartment_number' => 'nullable|integer|min:0',
            'base_price' => 'required|integer|min:0',
            'deposit' => 'nullable|integer|min:0',
            'type' => 'required|string|in:vip,deux_chambres,une_chambre,standard,deluxe,suite',
            'equipments' => 'nullable|array',
            'equipments.*' => 'string',
            'images' => 'nullable|array',
            'images.*' => 'string',
            'videos' => 'nullable|array',
            'videos.*' => 'string',
            'status' => 'nullable|string|in:available,unavailable',
        ]);

        $room = Room::create([
            'name' => $request->name,
            'slug' => Str::slug($request->name),
            'description' => $request->description,
            'max_occupants' => $request->max_occupants,
            'apartment_number' => $request->apartment_number,
            'base_price' => $request->base_price,
            'deposit' => $request->deposit,
            'type' => $request->type,
            'equipments' => $request->equipments ?? [],
            'images' => $request->images ?? [],
            'videos' => $request->videos ?? [],
            'status' => $request->status ?? 'available',
        ]);

        $this->syncCategoryPrice($room);

        return response()->json([
            'message' => 'Appartement créé avec succès.',
            'room' => $room,
        ], 201);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(Room::findOrFail($id));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $room = Room::findOrFail($id);

        $request->validate([
            'name' => 'sometimes|required|string|max:255|unique:rooms,name,'.$room->id,
            'description' => 'sometimes|required|string',
            'max_occupants' => 'sometimes|required|integer|min:1',
            'apartment_number' => 'sometimes|nullable|integer|min:0',
            'base_price' => 'sometimes|required|integer|min:0',
            'deposit' => 'sometimes|nullable|integer|min:0',
            'type' => 'sometimes|required|string|in:vip,deux_chambres,une_chambre,standard,deluxe,suite',
            'equipments' => 'nullable|array',
            'equipments.*' => 'string',
            'images' => 'nullable|array',
            'images.*' => 'string',
            'videos' => 'nullable|array',
            'videos.*' => 'string',
            'status' => 'sometimes|required|string|in:available,unavailable',
        ]);

        $data = $request->only([
            'name',
            'description',
            'max_occupants',
            'apartment_number',
            'base_price',
            'deposit',
            'type',
            'equipments',
            'images',
            'videos',
            'status',
        ]);

        if (array_key_exists('name', $data)) {
            $data['slug'] = Str::slug($data['name']);
        }

        $room->update($data);
        $room = $room->fresh();
        $this->syncCategoryPrice($room);

        return response()->json([
            'message' => 'Appartement mis à jour avec succès.',
            'room' => $room,
        ]);
    }

    public function uploadMedia(Request $request, string $id): JsonResponse
    {
        $room = Room::findOrFail($id);

        $data = $request->validate([
            'kind' => 'required|in:images,videos',
            'file' => [
                'required',
                'file',
                $request->input('kind') === 'videos'
                    ? 'mimetypes:video/mp4,video/quicktime,video/x-msvideo,video/webm|max:51200'
                    : 'mimes:jpg,jpeg,png,webp,avif|max:10240',
            ],
        ]);

        $path = $request->file('file')->store("rooms/{$room->slug}/{$data['kind']}", 'public');
        $url = Storage::url($path);
        if (! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
            $url = $request->getSchemeAndHttpHost().$url;
        }
        $media = $room->{$data['kind']} ?? [];
        $media[] = $url;

        $room->update([
            $data['kind'] => $media,
        ]);

        return response()->json([
            'message' => $data['kind'] === 'images'
                ? 'Photo ajoutée avec succès.'
                : 'Vidéo ajoutée avec succès.',
            'url' => $url,
            'room' => $room->fresh(),
        ], 201);
    }

    public function destroy(string $id): JsonResponse
    {
        $room = Room::findOrFail($id);

        // La suppression d'un appartement efface en cascade ses reservations
        // (factures, paiements) : on la refuse des qu'il a un historique.
        if ($room->reservations()->exists()) {
            return response()->json([
                'message' => 'Cet appartement a déjà des réservations : il ne peut pas être supprimé. Bloquez-le plutôt pour le retirer de la vente.',
            ], 422);
        }

        $room->delete();
        $this->syncCategoryPrice($room);

        return response()->json([
            'message' => 'Appartement supprimé avec succès.',
        ]);
    }

    private function syncCategoryPrice(Room $room): void
    {
        if (! in_array($room->type, RoomCategory::TYPES, true)) {
            return;
        }

        $category = RoomCategory::where('type', $room->type)->first();

        if (! $category) {
            return;
        }

        if ($room->type === 'vip') {
            $minPrice = Room::where('type', 'vip')->min('base_price');
            $category->update([
                'price_per_night' => (int) ($minPrice ?? $room->base_price),
            ]);
        }
    }
}
