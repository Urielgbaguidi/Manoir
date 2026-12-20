<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reservations\StoreStayExtensionRequest;
use App\Models\Reservation;
use App\Models\RoomCategory;
use App\Models\StayExtension;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Demandes de prolongation cote client.
 *
 * Regles verifiees ici, pas seulement dans l'interface :
 *  1. le client occupe deja l'appartement (sejour paye, arrivee passee) ;
 *  2. au moins une journee du sejour est deja passee ;
 *  3. il saisit une nouvelle date de depart, posterieure a l'actuelle ;
 *  4. la demande attend la validation de l'administration ;
 *  5. le paiement n'est possible qu'apres cette validation.
 */
class StayExtensionController extends Controller
{
    public function index(Request $request, string $id): JsonResponse
    {
        $reservation = Reservation::where('user_id', $request->user()->id)->findOrFail($id);

        StayExtension::expireOverdue();

        return response()->json([
            'extensions' => $reservation->extensions()->with(['payments', 'voucher'])->get(),
            'can_request' => $reservation->canRequestStayExtension(),
            'refusal_reason' => $reservation->stayExtensionRefusal(),
        ]);
    }

    public function store(StoreStayExtensionRequest $request, string $id, RequestMailer $mailer): JsonResponse
    {
        StayExtension::expireOverdue();

        $result = DB::transaction(function () use ($request, $id) {
            /** @var Reservation $reservation */
            $reservation = Reservation::where('user_id', $request->user()->id)
                ->with('room')
                ->lockForUpdate()
                ->findOrFail($id);

            if ($refusal = $reservation->stayExtensionRefusal()) {
                return response()->json(['message' => $refusal], 422);
            }

            $terms = $this->terms($reservation, $request->validated('new_check_out'));

            if ($terms instanceof JsonResponse) {
                return $terms;
            }

            return StayExtension::create([
                'reservation_id' => $reservation->id,
                'user_id' => $reservation->user_id,
                'status' => StayExtension::STATUS_PENDING,
                ...$terms,
            ]);
        }, attempts: 3);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $extension = $result->load('reservation');

        ReservationNotificationService::sendOnce(
            $extension->reservation,
            'extension_requested_'.$extension->id,
            "Votre demande de prolongation du séjour #{$extension->reservation_id} jusqu’au {$extension->requested_check_out->format('d/m/Y')} a été envoyée. Le paiement s’ouvrira après validation par l’équipe du Manoir."
        );

        $mailer->newExtensionRequest($extension);

        return response()->json([
            'message' => 'Votre demande de prolongation a été envoyée. Vous serez prévenu dès sa validation.',
            'extension' => $extension->fresh(),
        ], 201);
    }

    /**
     * Modification de la date demandee, tant que l'administration n'a pas
     * traite la demande. Le prix est recalcule et l'administration prevenue.
     */
    public function update(StoreStayExtensionRequest $request, string $id, RequestMailer $mailer): JsonResponse
    {
        $extension = StayExtension::where('user_id', $request->user()->id)->findOrFail($id);

        $result = DB::transaction(function () use ($request, $extension): StayExtension|JsonResponse {
            $reservation = Reservation::whereKey($extension->reservation_id)->with('room')->lockForUpdate()->firstOrFail();

            // Statut relu sous verrou : l'administration a pu traiter la
            // demande entre-temps.
            $locked = StayExtension::whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== StayExtension::STATUS_PENDING) {
                return response()->json([
                    'message' => 'Seule une demande de prolongation encore en attente de validation peut être modifiée.',
                ], 422);
            }

            if ($refusal = $reservation->stayExtensionRefusal(except: $locked)) {
                return response()->json(['message' => $refusal], 422);
            }

            $terms = $this->terms($reservation, $request->validated('new_check_out'));

            if ($terms instanceof JsonResponse) {
                return $terms;
            }

            $locked->update($terms);

            return $locked;
        }, attempts: 3);

        if ($result instanceof JsonResponse) {
            return $result;
        }

        if ($result->wasChanged('requested_check_out')) {
            $mailer->extensionRequestUpdated($result);
        }

        return response()->json([
            'message' => 'Votre demande de prolongation a été modifiée. L\'équipe du Manoir en est informée.',
            'extension' => $result->fresh(),
        ]);
    }

    /**
     * Annulation d'une demande de prolongation par le client, tant qu'elle
     * n'est pas payee (en attente de validation ou de paiement). Les nuits
     * retenues se liberent et l'administration est prevenue par mail.
     */
    public function cancel(Request $request, string $id, RequestMailer $mailer): JsonResponse
    {
        StayExtension::expireOverdue();

        $extension = DB::transaction(function () use ($request, $id): StayExtension|JsonResponse {
            /** @var StayExtension $extension */
            $extension = StayExtension::where('user_id', $request->user()->id)
                ->lockForUpdate()
                ->findOrFail($id);

            if (! in_array($extension->status, StayExtension::OPEN_STATUSES, true)) {
                return response()->json([
                    'message' => 'Cette demande de prolongation ne peut plus être annulée.',
                ], 422);
            }

            if ($extension->isPaymentBeingConfirmed()) {
                return response()->json([
                    'message' => 'Un paiement est en cours de confirmation pour cette prolongation. Attendez son résultat avant de l\'annuler.',
                ], 422);
            }

            $extension->update([
                'status' => StayExtension::STATUS_CANCELLED,
                'processed_at' => now(),
            ]);

            return $extension;
        }, attempts: 3);

        if ($extension instanceof JsonResponse) {
            return $extension;
        }

        $extension->load(['reservation.user', 'reservation.room']);

        ReservationNotificationService::sendOnce(
            $extension->reservation,
            'extension_cancelled_'.$extension->id,
            "Votre demande de prolongation jusqu’au {$extension->requested_check_out->format('d/m/Y')} est annulée. Votre départ reste prévu le {$extension->previous_check_out->format('d/m/Y')}."
        );

        $mailer->extensionCancelled($extension);

        return response()->json([
            'message' => 'Votre demande de prolongation est annulée.',
            'extension' => $extension->fresh(),
        ]);
    }

    /**
     * Dates et prix d'une prolongation jusqu'a la date donnee, ou le refus.
     *
     * @return array<string, int|string>|JsonResponse
     */
    private function terms(Reservation $reservation, string $requestedCheckOut): array|JsonResponse
    {
        $currentCheckOut = $reservation->check_out->copy()->startOfDay();
        $newCheckOut = Carbon::parse($requestedCheckOut)->startOfDay();

        if ($newCheckOut->lessThanOrEqualTo($currentCheckOut)) {
            return response()->json([
                'message' => 'La nouvelle date de départ doit être postérieure à la date de départ actuelle ('.$currentCheckOut->format('d/m/Y').').',
            ], 422);
        }

        $nights = (int) $currentCheckOut->diffInDays($newCheckOut);
        $totalNights = (int) $reservation->check_in->copy()->startOfDay()->diffInDays($newCheckOut);

        if ($totalNights > (int) config('booking.max_nights', 90)) {
            return response()->json([
                'message' => 'La durée totale du séjour ne peut excéder '.config('booking.max_nights', 90).' nuits.',
            ], 422);
        }

        if (! $reservation->room->isAvailableForDates(
            $currentCheckOut->toDateString(),
            $newCheckOut->toDateString(),
            $reservation->id
        )) {
            return response()->json([
                'message' => 'L\'appartement n\'est pas disponible jusqu\'à cette date. Essayez une date de départ plus proche.',
            ], 422);
        }

        $category = RoomCategory::where('type', $reservation->category_type ?: $reservation->room->type)->first();
        $pricePerNight = (int) ($reservation->room->base_price ?: $category?->price_per_night ?: 0);

        return [
            'previous_check_out' => $currentCheckOut->toDateString(),
            'requested_check_out' => $newCheckOut->toDateString(),
            'nights' => $nights,
            'price_per_night' => $pricePerNight,
            'amount' => $nights * $pricePerNight,
        ];
    }
}
