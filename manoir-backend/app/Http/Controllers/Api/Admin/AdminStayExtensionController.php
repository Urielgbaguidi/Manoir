<?php

namespace App\Http\Controllers\Api\Admin;

use App\Actions\StayExtensions\ApproveStayExtension;
use App\Actions\StayExtensions\RejectStayExtension;
use App\Exceptions\BusinessRuleBroken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminTableRequest;
use App\Http\Requests\Admin\ApproveDemandRequest;
use App\Http\Requests\Admin\RejectDemandRequest;
use App\Models\StayExtension;
use Illuminate\Http\JsonResponse;

/**
 * Demandes de prolongation cote administration.
 */
class AdminStayExtensionController extends Controller
{
    public function index(AdminTableRequest $request): JsonResponse
    {
        StayExtension::expireOverdue();

        $query = StayExtension::query()
            ->with(['user', 'reservation.room', 'reservation.user', 'payments', 'voucher'])
            ->when($request->validated('status'), fn ($q, $statuses) => $q->whereIn('status', $statuses))
            ->when($request->validated('room_id'), fn ($q, $roomId) => $q->whereHas('reservation', fn ($r) => $r->where('room_id', $roomId)));

        $from = $request->validated('date_from');
        $to = $request->validated('date_to');

        if ($request->validated('date_field') === 'created') {
            $query->when($from, fn ($q) => $q->whereDate('created_at', '>=', $from))
                ->when($to, fn ($q) => $q->whereDate('created_at', '<=', $to));
        } else {
            // Chevauchement entre la periode et les nuits demandees.
            $query->when($to, fn ($q) => $q->whereDate('previous_check_out', '<=', $to))
                ->when($from, fn ($q) => $q->whereDate('requested_check_out', '>=', $from));
        }

        if ($client = $request->validated('client')) {
            $term = $request->likeTerm($client);
            $query->whereHas('user', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', $term)
                ->orWhere('email', 'like', $term)
                ->orWhere('phone', 'like', $term)));
        }

        if ($search = $request->validated('search')) {
            $term = $request->likeTerm($search);
            $digits = ltrim($search, '#');
            $query->where(fn ($q) => $q
                ->when(ctype_digit($digits), fn ($q) => $q->orWhere('id', (int) $digits)->orWhere('reservation_id', (int) $digits))
                ->orWhereHas('user', fn ($q) => $q->where('name', 'like', $term)->orWhere('email', 'like', $term)->orWhere('phone', 'like', $term))
                ->orWhereHas('reservation.room', fn ($q) => $q->where('name', 'like', $term)->orWhere('apartment_number', 'like', $term)));
        }

        $sort = $request->sortColumn([
            'id' => 'id',
            'created_at' => 'created_at',
            'requested_check_out' => 'requested_check_out',
            'status' => 'status',
            'amount' => 'amount',
        ], 'created_at');

        return response()->json(
            $query->orderBy($sort, $request->direction())->orderByDesc('id')->paginate($request->perPage())
        );
    }

    public function approve(ApproveDemandRequest $request, string $id, ApproveStayExtension $approveStayExtension): JsonResponse
    {
        $extension = StayExtension::with('reservation')->findOrFail($id);

        try {
            $approved = $approveStayExtension->handle($extension, $request->validated('admin_notes'));
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Prolongation validée. Le client a été prévenu par email et peut maintenant payer.',
            'extension' => $approved,
        ]);
    }

    public function reject(RejectDemandRequest $request, string $id, RejectStayExtension $rejectStayExtension): JsonResponse
    {
        $extension = StayExtension::with('reservation.user')->findOrFail($id);

        try {
            $rejected = $rejectStayExtension->handle($extension, $request->validated('admin_notes'));
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Prolongation refusée. Le motif a été envoyé au client.',
            'extension' => $rejected,
        ]);
    }
}
