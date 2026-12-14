<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reviews\SaveReviewRequest;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Room;
use App\Services\Notifications\RequestMailer;
use Illuminate\Http\JsonResponse;

/**
 * Avis des clients.
 *
 * - Public : avis visibles d'un appartement, avec la note moyenne.
 * - Client : un avis par sejour termine, modifiable ensuite. Seul un client
 *   ayant reellement sejourne dans l'appartement peut le noter.
 */
class ReviewController extends Controller
{
    /** Nombre maximal d'avis renvoyes pour un appartement. */
    private const PUBLIC_LIMIT = 50;

    public function index(string $slug): JsonResponse
    {
        $room = Room::where('slug', $slug)->firstOrFail();

        $visible = $room->reviews()->visible();

        return response()->json([
            'average' => round((float) (clone $visible)->avg('rating'), 1),
            'count' => (clone $visible)->count(),
            'reviews' => (clone $visible)
                ->with(['user:id,name', 'reservation:id,check_out'])
                ->latest()
                ->limit(self::PUBLIC_LIMIT)
                ->get()
                ->map(fn (Review $review) => $review->toPublicArray()),
        ]);
    }

    /**
     * Cree ou modifie l'avis du client sur un de ses sejours termines.
     */
    public function save(SaveReviewRequest $request, string $id, RequestMailer $mailer): JsonResponse
    {
        Reservation::completeFinishedStays($request->user()->id);

        $reservation = Reservation::where('user_id', $request->user()->id)
            ->with('room')
            ->findOrFail($id);

        if (! $reservation->canBeReviewed()) {
            return response()->json([
                'message' => 'Vous pourrez donner votre avis une fois votre séjour terminé.',
            ], 422);
        }

        $review = Review::updateOrCreate(
            ['reservation_id' => $reservation->id],
            [
                'user_id' => $reservation->user_id,
                'room_id' => $reservation->room_id,
                'rating' => $request->integer('rating'),
                'comment' => $request->validated('comment'),
            ]
        );

        if ($review->wasRecentlyCreated) {
            $mailer->newReview($review);
        }

        return response()->json([
            'message' => $review->wasRecentlyCreated
                ? 'Merci pour votre avis.'
                : 'Votre avis a été modifié.',
            'review' => $review->fresh(),
        ], $review->wasRecentlyCreated ? 201 : 200);
    }
}
