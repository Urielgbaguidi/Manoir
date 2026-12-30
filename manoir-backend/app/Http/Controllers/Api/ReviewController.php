<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reviews\SaveReviewRequest;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Room;
use App\Services\CatalogueCache;
use Illuminate\Http\JsonResponse;

/**
 * Avis des clients.
 *
 * - Public : avis visibles d'un appartement, avec la note moyenne.
 * - Client : un avis par sejour, des l'arrivee, modifiable jusqu'a la fin du
 *   sejour. Seul un client de l'appartement peut le noter.
 *
 * Aucun mail : l'equipe lit les avis dans l'administration.
 */
class ReviewController extends Controller
{
    public function index(string $slug, CatalogueCache $catalogue): JsonResponse
    {
        $room = Room::where('slug', $slug)->firstOrFail();

        return response()->json($catalogue->avis($room));
    }

    /**
     * Cree l'avis du client sur un de ses sejours, ou le modifie pendant le sejour.
     */
    public function save(SaveReviewRequest $request, string $id): JsonResponse
    {
        Reservation::completeFinishedStays($request->user()->id);

        $reservation = Reservation::where('user_id', $request->user()->id)
            ->with(['room', 'review'])
            ->findOrFail($id);

        if (! $reservation->canBeReviewed()) {
            return response()->json([
                'message' => $reservation->review
                    ? 'Votre séjour est terminé : votre avis ne peut plus être modifié.'
                    : 'Vous pourrez donner votre avis à partir de votre arrivée.',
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

        return response()->json([
            'message' => $review->wasRecentlyCreated
                ? 'Merci pour votre avis.'
                : 'Votre avis a été modifié.',
            'review' => $review->fresh(),
            'can_review' => $reservation->setRelation('review', $review)->canBeReviewed(),
        ], $review->wasRecentlyCreated ? 201 : 200);
    }
}
