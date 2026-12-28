<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reservations\CancelReservationRequest;
use App\Http\Requests\Reservations\StoreReservationRequest;
use App\Http\Requests\Reservations\UpdateReservationRequest;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomCategory;
use App\Models\StayExtension;
use App\Services\GoogleCalendarWriter;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReservationController extends Controller
{
    /**
     * Demande de reservation : gratuite, sans paiement. Elle passe EN_ATTENTE
     * et l'administration est prevenue par mail ; le paiement ne s'ouvre
     * qu'apres validation.
     */
    public function store(StoreReservationRequest $request, RequestMailer $mailer): JsonResponse
    {
        Reservation::refreshTimeBasedStatuses();

        $category = RoomCategory::where('type', $request->category_type)->firstOrFail();

        if ($category->is_blocked) {
            return response()->json([
                'message' => 'Cette catégorie est indisponible pour le moment.',
            ], 422);
        }

        $preferredRoomId = $request->integer('room_id') ?: null;

        // Une demande ou un sejour deja en cours sur cet appartement : le
        // client gere celui-ci plutot que d'en cumuler un second. Verifie avant
        // la disponibilite, sinon son propre sejour paye lui serait annonce
        // comme « appartement indisponible ».
        if ($preferredRoomId && $response = $this->duplicateRequestResponse((int) Auth::id(), $preferredRoomId)) {
            return $response;
        }

        $room = $category->availableRoomForDates($request->check_in, $request->check_out, $preferredRoomId);

        if ($room && $response = $this->duplicateRequestResponse((int) Auth::id(), $room->id)) {
            return $response;
        }

        if (! $room) {
            // Le client choisit desormais un appartement precis : lui repondre
            // « aucun appartement disponible » serait faux si un autre de la
            // meme categorie est libre.
            if ($preferredRoomId) {
                $libres = $category->rooms()
                    ->where('status', 'available')
                    ->whereNotNull('apartment_number')
                    ->orderBy('apartment_number')
                    ->get()
                    ->filter(fn (Room $autre) => $autre->isAvailableForDates($request->check_in, $request->check_out))
                    ->pluck('apartment_number')
                    ->values();

                return response()->json([
                    'message' => $libres->isEmpty()
                        ? 'Cet appartement n\'est pas disponible sur ces dates, et aucun autre de cette catégorie ne l\'est non plus.'
                        : 'Cet appartement n\'est pas disponible sur ces dates. Appartement(s) libre(s) : N°'.$libres->join(', N°'),
                    'alternatives' => $libres->all(),
                ], 422);
            }

            return response()->json([
                'message' => 'Aucun appartement disponible pour ces dates. Veuillez choisir d\'autres dates.',
            ], 422);
        }

        $checkIn = Carbon::parse($request->check_in)->startOfDay();
        $checkOut = Carbon::parse($request->check_out)->startOfDay();
        $nights = max(1, $checkIn->diffInDays($checkOut));

        // Garde-fou: duree de sejour raisonnable.
        if ($nights > (int) config('booking.max_nights', 90)) {
            return response()->json([
                'message' => 'La durée du séjour ne peut excéder '.config('booking.max_nights', 90).' nuits.',
            ], 422);
        }

        // De 1 a 10, impose par StoreReservationRequest.
        $guests = $request->integer('guests');

        // Les tarifs de l'appartement priment sur ceux de la categorie : chaque
        // appartement est choisi individuellement et affiche son propre prix.
        $pricePerNight = (int) ($room->base_price ?: $category->price_per_night);
        $stayAmount = $nights * $pricePerNight;

        // Paiement integral apres validation : pas d'acompte. La demande ne
        // retient pas l'appartement ; la disponibilite est reverifiee au
        // moment de la validation par l'administration.
        $reservation = Reservation::create([
            'user_id' => Auth::id(),
            'room_id' => $room->id,
            'category_type' => $category->type,
            'check_in' => $request->validated('check_in'),
            'check_out' => $request->validated('check_out'),
            'guests' => $guests,
            'total_price' => $stayAmount,
            'deposit_daily_rate' => 0,
            'deposit_amount' => 0,
            'stay_amount' => $stayAmount,
            'status' => 'EN_ATTENTE',
            'special_requests' => $request->validated('special_requests'),
        ]);

        ReservationNotificationService::sendOnce(
            $reservation,
            'reservation_submitted',
            "Votre demande de réservation #{$reservation->id} a bien été envoyée. L’équipe du Manoir va l’examiner : vous recevrez un email dès sa validation, et le paiement s’ouvrira dans votre espace client."
        );

        $mailer->newReservationRequest($reservation);

        return response()->json([
            'message' => 'Votre demande a bien été envoyée. Vous serez prévenu par email dès sa validation ; aucun paiement n\'est demandé avant.',
            'reservation' => $reservation->load('room'),
        ], 201);
    }

    /**
     * Modification d'une demande encore EN_ATTENTE (pas encore traitee par
     * l'administration) : nouvelles dates, voyageurs, demandes speciales.
     * Le prix est recalcule et l'administration est prevenue.
     */
    public function update(UpdateReservationRequest $request, string $id, RequestMailer $mailer): JsonResponse
    {
        $reservation = Reservation::where('user_id', Auth::id())
            ->with(['room', 'user'])
            ->findOrFail($id);

        if ($reservation->status !== 'EN_ATTENTE') {
            return response()->json([
                'message' => 'Seule une demande encore en attente de validation peut être modifiée.',
            ], 422);
        }

        $room = $reservation->room;

        if (! $room) {
            return response()->json(['message' => 'Cette demande ne peut pas être modifiée.'], 422);
        }

        $checkIn = Carbon::parse($request->validated('check_in'))->startOfDay();
        $checkOut = Carbon::parse($request->validated('check_out'))->startOfDay();
        $nights = max(1, (int) $checkIn->diffInDays($checkOut));

        if ($nights > (int) config('booking.max_nights', 90)) {
            return response()->json([
                'message' => 'La durée du séjour ne peut excéder '.config('booking.max_nights', 90).' nuits.',
            ], 422);
        }

        $guests = $request->integer('guests');

        if (! $room->isAvailableForDates($checkIn->toDateString(), $checkOut->toDateString(), $reservation->id)) {
            return response()->json([
                'message' => 'L\'appartement n\'est pas disponible sur ces nouvelles dates. Essayez d\'autres dates.',
            ], 422);
        }

        $category = RoomCategory::where('type', $reservation->category_type ?: $room->type)->first();
        $pricePerNight = (int) ($room->base_price ?: $category?->price_per_night ?: 0);
        $stayAmount = $nights * $pricePerNight;

        // Statut relu sous verrou : l'administration a pu traiter la demande
        // entre-temps, et une demande validee ne doit plus changer de dates.
        $updated = DB::transaction(function () use ($reservation, $request, $checkIn, $checkOut, $guests, $stayAmount): Reservation|false {
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'EN_ATTENTE') {
                return false;
            }

            $locked->update([
                'check_in' => $checkIn->toDateString(),
                'check_out' => $checkOut->toDateString(),
                'guests' => $guests,
                'special_requests' => $request->validated('special_requests'),
                'total_price' => $stayAmount,
                'stay_amount' => $stayAmount,
            ]);

            return $locked;
        }, attempts: 3);

        if (! $updated) {
            return response()->json([
                'message' => 'Votre demande vient d\'être traitée par l\'équipe du Manoir : elle ne peut plus être modifiée.',
            ], 422);
        }

        if ($updated->wasChanged(['check_in', 'check_out', 'guests', 'special_requests'])) {
            $mailer->reservationRequestUpdated($reservation->fresh(['user', 'room']));
        }

        return response()->json([
            'message' => 'Votre demande a été modifiée. L\'équipe du Manoir en est informée.',
            'reservation' => $reservation->fresh(['room', 'payments', 'user', 'extensions', 'vouchers', 'review']),
        ]);
    }

    /**
     * Refus (409) quand le client a deja une reservation vivante sur cet
     * appartement ; l'identifiant permet au site de l'y renvoyer.
     */
    private function duplicateRequestResponse(int $userId, int $roomId): ?JsonResponse
    {
        $existing = Reservation::activeForUserAndRoom($userId, $roomId);

        if (! $existing) {
            return null;
        }

        return response()->json([
            'message' => $existing->duplicateRequestMessage(),
            'existing_reservation_id' => $existing->id,
            'existing_reservation_status' => $existing->status,
        ], 409);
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
            ->get();

        return response()->json($payments);
    }

    /**
     * Annulation par le client, avant l'arrivee. Pour un sejour deja paye, il
     * donne un motif, transmis par mail a l'administration : c'est elle qui
     * traite le remboursement, le site n'en calcule ni n'en promet aucun.
     */
    public function cancel(CancelReservationRequest $request, string $id, RequestMailer $mailer, GoogleCalendarWriter $calendar): JsonResponse
    {
        $reservation = Reservation::where('user_id', Auth::id())
            ->with(['room', 'payments', 'user'])
            ->findOrFail($id);

        $reservation->expireIfPaymentDeadlinePassed();

        $reason = $request->validated('reason');

        // Le client vient d'annuler lui-meme : un mail ne lui apprendrait rien
        // pour une simple demande ou un sejour en cours.
        $mailClient = true;

        $refusal = DB::transaction(function () use ($reservation, $reason, &$mailClient): ?JsonResponse {
            // Statut relu sous verrou : un paiement a pu etre confirme
            // entre-temps, et un sejour paye ne s'annule pas sans motif.
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, Reservation::ACTIVE_STATUSES, true)) {
                return response()->json([
                    'message' => 'Cette réservation ne peut pas être annulée.',
                ], 422);
            }

            if ($locked->isPaymentBeingConfirmed()) {
                return response()->json([
                    'message' => 'Un paiement est en cours de confirmation pour cette réservation. Attendez son résultat avant de l\'annuler.',
                ], 422);
            }

            if ($reason === null && in_array($locked->status, ['SEJOUR_PAYE', 'CONFIRMEE'], true)) {
                throw ValidationException::withMessages([
                    'reason' => 'Indiquez le motif de votre annulation.',
                ]);
            }

            // Sejour paye commence (des le jour de l'arrivee) : annulable
            // jusqu'a la veille du depart. Les nuits restantes se liberent et
            // l'administration recoit le motif.
            $duringStay = $locked->isStayUnderway();

            if ($duringStay && ! $locked->check_out->copy()->startOfDay()->greaterThan(now()->startOfDay())) {
                return response()->json([
                    'message' => 'Votre séjour se termine aujourd\'hui : il ne peut plus être annulé.',
                ], 422);
            }

            if ($duringStay && $locked->extensions()->where('status', StayExtension::STATUS_PAYMENT_PROCESSING)->exists()) {
                return response()->json([
                    'message' => 'Le paiement d\'une prolongation est en cours de confirmation. Attendez son résultat avant d\'annuler votre séjour.',
                ], 422);
            }

            // Une arrivee prevue aujourd'hui reste annulable : le client doit
            // pouvoir se retracter dans la journee, et l'appartement se relouer le
            // soir meme. Seule une date d'arrivee DEPASSEE ferme l'annulation,
            // sauf pour un sejour paye en cours.
            if (! $duringStay && $locked->check_in->copy()->startOfDay()->lessThan(now()->startOfDay())) {
                return response()->json([
                    'message' => 'La date d\'arrivée est passée. Cette réservation ne peut plus être annulée.',
                ], 422);
            }

            $mailClient = $locked->status !== 'EN_ATTENTE' && ! $duringStay;

            $documentNumber = 'ANN-'.now()->format('Y').'-'.str_pad((string) $locked->id, 5, '0', STR_PAD_LEFT);

            $locked->update([
                'status' => 'ANNULEE',
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'cancellation_document_number' => $documentNumber,
            ]);

            // Une prolongation encore ouverte ne retient plus de nuits.
            $locked->extensions()
                ->whereIn('status', StayExtension::OPEN_STATUSES)
                ->update(['status' => StayExtension::STATUS_CANCELLED, 'processed_at' => now()]);

            return null;
        }, attempts: 3);

        if ($refusal) {
            return $refusal;
        }

        $reservation = $reservation->fresh(['room', 'payments', 'user']);

        // L'appartement redevient libre sur le site : il doit l'etre aussi dans
        // l'agenda, sinon la periode resterait barree sans raison.
        $calendar->reporterApresReponse($reservation);

        ReservationNotificationService::sendOnce(
            $reservation,
            'reservation_cancelled',
            $reservation->cancellationNotice()
        );

        // Administration alertee, client prevenu s'il y a lieu (envoi apres la reponse).
        $mailer->reservationCancelled($reservation, $mailClient);

        return response()->json([
            'message' => 'Réservation annulée avec succès.',
            'reservation' => $reservation,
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
