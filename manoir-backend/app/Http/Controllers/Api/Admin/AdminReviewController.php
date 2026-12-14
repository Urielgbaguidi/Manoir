<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminTableRequest;
use App\Models\Review;
use Illuminate\Http\JsonResponse;

/**
 * Moderation des avis : l'administration lit tous les avis et peut en
 * masquer un sur le site (propos injurieux, hors sujet...) ou le republier.
 * Rien n'est supprime.
 */
class AdminReviewController extends Controller
{
    private const STATUS_VISIBLE = 'VISIBLE';

    private const STATUS_HIDDEN = 'MASQUE';

    public function index(AdminTableRequest $request): JsonResponse
    {
        $statuses = $request->validated('status') ?? [];

        $query = Review::query()
            ->with(['user:id,name,email', 'room:id,name,apartment_number', 'reservation:id,check_in,check_out,created_at'])
            ->when($request->validated('room_id'), fn ($q, $roomId) => $q->where('room_id', $roomId))
            ->when(in_array(self::STATUS_VISIBLE, $statuses, true) && ! in_array(self::STATUS_HIDDEN, $statuses, true), fn ($q) => $q->whereNull('hidden_at'))
            ->when(in_array(self::STATUS_HIDDEN, $statuses, true) && ! in_array(self::STATUS_VISIBLE, $statuses, true), fn ($q) => $q->whereNotNull('hidden_at'));

        if ($search = $request->validated('search')) {
            $term = $request->likeTerm($search);
            $query->where(fn ($q) => $q
                ->where('comment', 'like', $term)
                ->orWhereHas('user', fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term))
                ->orWhereHas('room', fn ($q) => $q->where('name', 'like', $term)->orWhere('apartment_number', 'like', $term)));
        }

        $sort = $request->sortColumn([
            'created_at' => 'created_at',
            'rating' => 'rating',
        ], 'created_at');

        return response()->json(
            $query->orderBy($sort, $request->direction())->orderByDesc('id')->paginate($request->perPage())
        );
    }

    public function hide(string $id): JsonResponse
    {
        $review = Review::findOrFail($id);
        $review->forceFill(['hidden_at' => $review->hidden_at ?? now()])->save();

        return response()->json([
            'message' => 'Avis masqué : il n\'apparaît plus sur le site.',
            'review' => $review->fresh(['user:id,name,email', 'room:id,name,apartment_number']),
        ]);
    }

    public function publish(string $id): JsonResponse
    {
        $review = Review::findOrFail($id);
        $review->forceFill(['hidden_at' => null])->save();

        return response()->json([
            'message' => 'Avis republié sur le site.',
            'review' => $review->fresh(['user:id,name,email', 'room:id,name,apartment_number']),
        ]);
    }
}
