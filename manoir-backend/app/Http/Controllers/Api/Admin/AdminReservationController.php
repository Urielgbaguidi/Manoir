<?php

namespace App\Http\Controllers\Api\Admin;

use App\Actions\Reservations\ApproveReservation;
use App\Actions\Reservations\RejectReservation;
use App\Exceptions\BusinessRuleBroken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminTableRequest;
use App\Http\Requests\Admin\ApproveDemandRequest;
use App\Http\Requests\Admin\RejectDemandRequest;
use App\Models\Reservation;
use Illuminate\Http\JsonResponse;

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
            ->orderBy('id')
            ->get();

        return response()->json([
            'data' => $reservations,
        ]);
    }

    public function approve(ApproveDemandRequest $request, string $id, ApproveReservation $approveReservation): JsonResponse
    {
        $reservation = Reservation::with(['room', 'user'])->findOrFail($id);

        try {
            $approved = $approveReservation->handle($reservation, $request->validated('admin_notes'));
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Demande validée. Le client a été prévenu par email et peut maintenant payer son séjour.',
            'reservation' => $approved,
        ]);
    }

    public function reject(RejectDemandRequest $request, string $id, RejectReservation $rejectReservation): JsonResponse
    {
        $reservation = Reservation::with(['room', 'user'])->findOrFail($id);

        try {
            $rejected = $rejectReservation->handle($reservation, $request->validated('admin_notes'));
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Demande refusée. Le motif a été envoyé au client.',
            'reservation' => $rejected,
        ]);
    }
}
