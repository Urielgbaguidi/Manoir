<?php

namespace App\Http\Controllers\Api\Admin;

use App\Actions\Rooms\AddMedia;
use App\Http\Controllers\Controller;
use App\Models\RoomCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminRoomCategoryController extends Controller
{
    public function index(): JsonResponse
    {
        $categories = RoomCategory::orderBy('id')->get()
            ->map(fn (RoomCategory $category) => $this->withUnits($category));

        return response()->json($categories);
    }

    public function update(Request $request, string $category): JsonResponse
    {
        $roomCategory = RoomCategory::findBySlugOrType($category);

        if (! $roomCategory) {
            return response()->json(['message' => 'Catégorie introuvable.'], 404);
        }

        $data = $request->validate([
            'label' => 'sometimes|required|string|max:255',
            'rank_label' => 'sometimes|required|string|max:255',
            'short_description' => 'sometimes|required|string|max:500',
            'full_description' => 'sometimes|required|string',
            'price_per_night' => 'sometimes|required|integer|min:0',
            'deposit_per_day' => 'sometimes|required|integer|min:0',
            'is_blocked' => 'sometimes|boolean',
            'images' => 'sometimes|array',
            'images.*' => 'string',
            'videos' => 'sometimes|array',
            'videos.*' => 'string',
        ]);

        $roomCategory->update($data);

        return response()->json([
            'message' => 'Catégorie mise à jour avec succès.',
            'category' => $this->withUnits($roomCategory->fresh()),
        ]);
    }

    public function uploadMedia(Request $request, string $category, AddMedia $addMedia): JsonResponse
    {
        $roomCategory = RoomCategory::findBySlugOrType($category);

        if (! $roomCategory) {
            return response()->json(['message' => 'Catégorie introuvable.'], 404);
        }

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

        $url = $addMedia->handle($roomCategory, $data['kind'], $request->file('file'), "room-categories/{$roomCategory->type}", $request->getSchemeAndHttpHost());

        return response()->json([
            'message' => $data['kind'] === 'images'
                ? 'Photo ajoutée avec succès.'
                : 'Vidéo ajoutée avec succès.',
            'url' => $url,
            'category' => $this->withUnits($roomCategory->fresh()),
        ], 201);
    }

    private function withUnits(RoomCategory $category): RoomCategory
    {
        $category->setRelation(
            'units',
            $category->rooms()->orderBy('apartment_number')->orderBy('id')->get()
        );

        return $category;
    }
}
