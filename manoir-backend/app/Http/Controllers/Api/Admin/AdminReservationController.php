<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminTableRequest;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomCategory;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminReservationController extends Controller
{
    /**
     * Demandes de reservation, filtrees et paginees cote serveur.
     *
     * Filtres : statut (liste), periode (sejour ou date de demande),
     * appartement, client (nom, email, telephone), recherche libre.
     */
    public function index(AdminTableRequest $request): JsonResponse
    {
        Reservation::refreshTimeBasedStatuses();

        $query = Reservation::query()
            ->with(['user', 'room', 'payments', 'releasedByAdmin', 'extensions', 'vouchers'])
            ->when($request->validated('status'), fn ($q, $statuses) => $q->whereIn('status', $statuses))
            ->when($request->validated('room_id'), fn ($q, $roomId) => $q->where('room_id', $roomId))
            ->when($request->filled('category_type'), fn ($q) => $q->where('category_type', (string) $request->input('category_type')));

        $this->applyPeriod($query, $request, 'check_in', 'check_out');

        if ($client = $request->validated('client')) {
            $term = $request->likeTerm($client);
            $query->whereHas('user', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('phone', 'like', $term)));
        }

        if ($search = $request->validated('search')) {
            $term = $request->likeTerm($search);
            $query->where(fn ($q) => $q
                ->when(ctype_digit(ltrim($search, '#')), fn ($q) => $q->orWhere('id', (int) ltrim($search, '#')))
                ->orWhereHas('user', fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term))
                ->orWhereHas('room', fn ($q) => $q->where('name', 'like', $term)->orWhere('apartment_number', 'like', $term)));
        }

        $sort = $request->sortColumn([
            'id' => 'id',
            'created_at' => 'created_at',
            'check_in' => 'check_in',
            'check_out' => 'check_out',
            'status' => 'status',
            'amount' => 'stay_amount',
        ], 'created_at');

        return response()->json(
            $query->orderBy($sort, $request->direction())->orderByDesc('id')->paginate($request->perPage())
        );
    }

    /**
     * Periode : chevauchement avec le sejour, ou date de la demande.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<*>  $query
     */
    private function applyPeriod($query, AdminTableRequest $request, string $startColumn, string $endColumn): void
    {
        $from = $request->validated('date_from');
        $to = $request->validated('date_to');

        if (! $from && ! $to) {
            return;
        }

        if ($request->validated('date_field') === 'created') {
            $query->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to));

            return;
        }

        $query->when($to, fn ($q) => $q->whereDate($startColumn, '<=', $to))
            ->when($from, fn ($q) => $q->whereDate($endColumn, '>=', $from));
    }

    public function occupiedRooms(): JsonResponse
    {
        Reservation::refreshTimeBasedStatuses();

        $today = now()->toDateString();

        $reservations = Reservation::with(['user', 'room', 'payments'])
            ->whereIn('status', ['CONFIRMEE', 'SEJOUR_PAYE'])
            ->whereDate('check_in', '<=', $today)
            ->whereDate('check_out', '>', $today)
            ->orderBy('check_out')
            ->get();

        return response()->json([
            'data' => $reservations,
        ]);
    }

    public function approve(Request $request, string $id, RequestMailer $mailer): JsonResponse
    {
        $request->validate([
            'admin_notes' => 'nullable|string|max:1000',
        ]);

        $reservation = Reservation::with(['room', 'user'])->findOrFail($id);
        Reservation::refreshTimeBasedStatuses();

        if ($reservation->status !== 'EN_ATTENTE') {
            return response()->json([
                'message' => 'Cette demande ne peut plus être confirmée.',
            ], 422);
        }

        // L'arrivee du jour meme est acceptee : c'est le cas courant d'un
        // appartement qui se libere le matin et se reloue le soir. Seule une
        // date deja passee condamne la demande.
        if ($reservation->check_in->copy()->startOfDay()->lessThan(now()->startOfDay())) {
            $reservation->update(['status' => 'EXPIREE']);

            return response()->json([
                'message' => 'La date d\'arrivée est déjà passée. Cette demande a expiré et ne peut plus être confirmée.',
            ], 422);
        }

        $category = RoomCategory::where('type', $reservation->category_type ?: $reservation->room->type)->first();

        if (! $category) {
            return response()->json(['message' => 'Catégorie introuvable pour cette demande.'], 422);
        }

        if ($category->is_blocked) {
            return response()->json([
                'message' => 'Cette catégorie est indisponible pour le moment.',
            ], 422);
        }

        // Verrou + verification + mise a jour dans UNE seule transaction : deux
        // validations concurrentes sont serialisees (anti double-booking).
        $result = DB::transaction(function () use ($reservation, $request, $category): Reservation|JsonResponse {
            // Toute la categorie est verrouillee : deux demandes pourraient se
            // rabattre en meme temps sur le meme appartement libre. Les verrous
            // passent avant toute autre lecture, sinon MySQL repondrait avec
            // l'etat de la base d'avant l'attente.
            Room::where('type', $category->type)
                ->orWhere('id', $reservation->room_id)
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            // Le client a pu annuler ou changer ses dates entre-temps.
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'EN_ATTENTE') {
                return response()->json(['message' => 'Cette demande ne peut plus être confirmée.'], 422);
            }

            $checkIn = $locked->check_in->toDateString();
            $checkOut = $locked->check_out->toDateString();
            $room = $locked->room;

            if (! $room->isAvailableForDates($checkIn, $checkOut, $locked->id)) {
                if ($category->type === 'vip') {
                    return response()->json(['message' => 'Cet appartement VIP est déjà bloqué pour ces dates.'], 422);
                }

                $room = $category->availableRoomForDates($checkIn, $checkOut, null, $locked->id);

                if (! $room) {
                    return response()->json(['message' => 'Aucun appartement libre pour ces dates.'], 422);
                }
            }

            $locked->update([
                'room_id' => $room->id,
                'status' => 'VALIDEE_PAIEMENT_REQUIS',
                'admin_notes' => $request->admin_notes,
                'approved_at' => now(),
                // Meme delai que celui accorde a la reservation directe,
                // sans jamais deborder du jour d'arrivee : au-dela la
                // demande expirerait avant l'echeance et le client paierait
                // dans le vide.
                'payment_deadline' => now()
                    ->addHours(max(1, (int) config('booking.hold_hours', 12)))
                    ->min($locked->check_in->copy()->endOfDay()),
            ]);

            return $locked;
        });

        if ($result instanceof JsonResponse) {
            return $result;
        }

        $approvedReservation = $result->fresh(['room', 'user', 'payments']);
        $amount = number_format($approvedReservation->amountDue(), 0, ',', ' ');
        ReservationNotificationService::sendOnce(
            $approvedReservation,
            'reservation_approved',
            "Votre demande #{$approvedReservation->id} a été validée. Réglez votre séjour ({$amount} FCFA) dans votre espace client avant le {$approvedReservation->payment_deadline->format('d/m/Y à H:i')}."
        );

        // Confirmation au client par email (file d'attente, sans bloquer).
        $mailer->reservationApproved($approvedReservation);

        return response()->json([
            'message' => 'Demande validée. Le client a été prévenu par email et peut maintenant payer son séjour.',
            'reservation' => $approvedReservation,
        ]);
    }

    public function reject(Request $request, string $id, RequestMailer $mailer): JsonResponse
    {
        $request->validate([
            'admin_notes' => 'required|string|max:1000',
        ]);

        $reservation = Reservation::with(['room', 'user'])->findOrFail($id);

        $refusal = DB::transaction(function () use ($reservation, $request): ?JsonResponse {
            // Statut relu sous verrou : un paiement a pu etre confirme entre-temps.
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['EN_ATTENTE', 'VALIDEE_PAIEMENT_REQUIS'], true)) {
                return response()->json([
                    'message' => 'Cette demande ne peut plus être refusée.',
                ], 422);
            }

            $hasPaymentInProgress = $locked->payments()
                ->whereIn('status', ['pending', 'success'])
                ->where('created_at', '>', now()->subMinutes(30))
                ->exists();

            if ($hasPaymentInProgress) {
                return response()->json([
                    'message' => 'Un paiement est en cours pour cette demande : elle ne peut pas être refusée pour le moment.',
                ], 422);
            }

            $locked->update([
                'status' => 'REFUSEE',
                'admin_notes' => $request->admin_notes,
            ]);

            return null;
        });

        if ($refusal) {
            return $refusal;
        }

        $mailer->reservationRejected($reservation->fresh(['room', 'user']));

        ReservationNotificationService::sendOnce(
            $reservation,
            'reservation_rejected',
            "Votre demande de réservation #{$reservation->id} a été refusée. Motif : {$request->admin_notes}."
        );

        return response()->json([
            'message' => 'Demande refusée. Le motif a été envoyé au client.',
            'reservation' => $reservation->fresh(['room', 'user', 'payments']),
        ]);
    }

    public function checkConflicts(Request $request): JsonResponse
    {
        $request->validate([
            'category_type' => 'required|string|in:'.implode(',', RoomCategory::TYPES),
            'check_in' => 'required|date',
            'check_out' => 'required|date|after:check_in',
            'exclude_reservation_id' => 'nullable|exists:reservations,id',
        ]);

        $query = Reservation::with(['user', 'room'])
            ->where('category_type', $request->category_type)
            // Meme regle que la disponibilite publique : le blocage d'attente
            // compte tant que l'echeance de paiement n'est pas passee.
            ->where(function ($query) {
                $query->whereIn('status', ['CONFIRMEE', 'SEJOUR_PAYE'])
                    ->orWhere(function ($query) {
                        $query->where('status', 'VALIDEE_PAIEMENT_REQUIS')
                            ->where(function ($query) {
                                $query->whereNull('payment_deadline')
                                    ->orWhere('payment_deadline', '>', now());
                            });
                    });
            })
            ->where(function ($query) use ($request) {
                $query->where('check_in', '<', $request->check_out)
                    ->where('check_out', '>', $request->check_in);
            });

        if ($request->filled('exclude_reservation_id')) {
            $query->where('id', '!=', $request->exclude_reservation_id);
        }

        $conflicts = $query->get();

        return response()->json([
            'has_conflicts' => $conflicts->isNotEmpty(),
            'conflicts' => $conflicts,
        ]);
    }
}
