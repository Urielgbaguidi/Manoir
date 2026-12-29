<?php

namespace App\Http\Controllers\Api;

use App\Actions\Reservations\CancelReservation;
use App\Actions\Reservations\CreateReservation;
use App\Actions\Reservations\UpdateReservation;
use App\Exceptions\ApartmentMustBeFree;
use App\Exceptions\ApartmentMustNotBeRequestedTwice;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\CancellationMustHaveReason;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reservations\CancelReservationRequest;
use App\Http\Requests\Reservations\StoreReservationRequest;
use App\Http\Requests\Reservations\UpdateReservationRequest;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\RoomCategory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class ReservationController extends Controller
{
    public function store(StoreReservationRequest $request, CreateReservation $createReservation): JsonResponse
    {
        $category = RoomCategory::where('type', $request->validated('category_type'))->firstOrFail();

        try {
            $reservation = $createReservation->handle(
                client: $request->user(),
                category: $category,
                checkIn: $request->validated('check_in'),
                checkOut: $request->validated('check_out'),
                guests: $request->integer('guests'),
                preferredRoomId: $request->integer('room_id') ?: null,
                specialRequests: $request->validated('special_requests'),
            );
        } catch (ApartmentMustNotBeRequestedTwice $refusal) {
            // L'identifiant permet au site d'y renvoyer le client.
            return $this->refusal($refusal, 409, [
                'existing_reservation_id' => $refusal->existing->id,
                'existing_reservation_status' => $refusal->existing->status,
            ]);
        } catch (ApartmentMustBeFree $refusal) {
            return $this->refusal($refusal, details: $refusal->alternatives === null ? [] : ['alternatives' => $refusal->alternatives]);
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Votre demande a bien été envoyée. Vous serez prévenu par email dès sa validation ; aucun paiement n\'est demandé avant.',
            'reservation' => $reservation->load('room'),
        ], 201);
    }

    public function update(UpdateReservationRequest $request, string $id, UpdateReservation $updateReservation): JsonResponse
    {
        $reservation = Reservation::where('user_id', Auth::id())
            ->with(['room', 'user'])
            ->findOrFail($id);

        try {
            $updated = $updateReservation->handle(
                reservation: $reservation,
                checkIn: $request->validated('check_in'),
                checkOut: $request->validated('check_out'),
                guests: $request->integer('guests'),
                specialRequests: $request->validated('special_requests'),
            );
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Votre demande a été modifiée. L\'équipe du Manoir en est informée.',
            'reservation' => $updated->fresh(['room', 'payments', 'user', 'extensions', 'vouchers', 'review']),
        ]);
    }

    public function myReservations(): JsonResponse
    {
        Reservation::refreshTimeBasedStatuses(Auth::id());

        $reservations = Reservation::where('user_id', Auth::id())
            // Masquees par le client : elles restent en base et visibles cote
            // administration, mais n'encombrent plus sa liste.
            ->whereNull('client_hidden_at')
            ->with(['room', 'payments', 'user', 'extensions', 'vouchers', 'review'])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            // Le client voit s'il peut noter son sejour (sejour termine).
            ->each(fn (Reservation $reservation) => $reservation->setAttribute('can_review', $reservation->canBeReviewed()));

        return response()->json($reservations);
    }

    /**
     * Retire une reservation terminee de l'historique du client.
     *
     * Rien n'est supprime : factures, bons et montants encaisses doivent rester
     * consultables par l'administration et opposables en cas de litige.
     */
    public function masquer(string $id): JsonResponse
    {
        $reservation = Reservation::where('user_id', Auth::id())->findOrFail($id);

        $reservation->expireIfPaymentDeadlinePassed();
        $reservation->refresh();

        if (! $reservation->peutEtreMasquee()) {
            return response()->json([
                'message' => 'Cette réservation est encore en cours : elle ne peut pas être retirée de votre historique.',
            ], 422);
        }

        $reservation->forceFill(['client_hidden_at' => now()])->save();

        return response()->json(['message' => 'Réservation retirée de votre historique.']);
    }

    /**
     * Vide l'historique : masque d'un coup tout ce qui est termine.
     */
    public function viderHistorique(): JsonResponse
    {
        Reservation::refreshTimeBasedStatuses(Auth::id());

        $terminees = Reservation::where('user_id', Auth::id())
            ->whereNull('client_hidden_at')
            ->whereIn('status', Reservation::STATUTS_TERMINES)
            ->get()
            ->filter(fn (Reservation $reservation) => $reservation->peutEtreMasquee());

        foreach ($terminees as $reservation) {
            $reservation->forceFill(['client_hidden_at' => now()])->save();
        }

        $nombre = $terminees->count();

        return response()->json([
            'message' => $nombre === 0
                ? 'Votre historique est déjà vide.'
                : ($nombre === 1
                    ? 'Une réservation a été retirée de votre historique.'
                    : "{$nombre} réservations ont été retirées de votre historique."),
            'hidden' => $nombre,
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $reservation = Reservation::where('user_id', Auth::id())
            ->with(['room', 'payments', 'notifications', 'user', 'extensions', 'vouchers', 'review'])
            ->findOrFail($id);

        $reservation->expireIfPaymentDeadlinePassed();
        Reservation::completeFinishedStays(Auth::id());
        $reservation->refresh();
        $reservation->setAttribute('can_review', $reservation->canBeReviewed());

        return response()->json($reservation);
    }

    public function payments(string $id): JsonResponse
    {
        $reservation = Reservation::where('user_id', Auth::id())->findOrFail($id);
        $reservation->expireIfPaymentDeadlinePassed();

        $payments = Payment::where('reservation_id', $reservation->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();

        return response()->json($payments);
    }

    public function cancel(CancelReservationRequest $request, string $id, CancelReservation $cancelReservation): JsonResponse
    {
        $reservation = Reservation::where('user_id', Auth::id())
            ->with(['room', 'payments', 'user'])
            ->findOrFail($id);

        try {
            $cancelled = $cancelReservation->handle($reservation, $request->validated('reason'));
        } catch (CancellationMustHaveReason $refusal) {
            throw ValidationException::withMessages(['reason' => $refusal->getMessage()]);
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Réservation annulée avec succès.',
            'reservation' => $cancelled,
        ]);
    }

    public function markInvoiceDownloaded(Request $request, string $id): JsonResponse
    {
        $request->validate([
            'payment_type' => 'required|in:deposit,stay',
        ]);

        $reservation = Reservation::where('user_id', Auth::id())->findOrFail($id);
        $reservation->expireIfPaymentDeadlinePassed();

        $isStay = $request->payment_type === 'stay';
        $invoiceNumberField = $isStay ? 'stay_invoice_number' : 'deposit_invoice_number';
        $downloadedField = $isStay ? 'stay_invoice_downloaded' : 'deposit_invoice_downloaded';

        if (! $reservation->{$invoiceNumberField}) {
            return response()->json([
                'message' => 'Cette facture n\'est pas encore disponible.',
            ], 422);
        }

        $reservation->update([
            $downloadedField => true,
        ]);

        return response()->json([
            'message' => 'Facture marquee comme telechargee.',
            'reservation' => $reservation->fresh(['room', 'payments', 'user']),
        ]);
    }
}
