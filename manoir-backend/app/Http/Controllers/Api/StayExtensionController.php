<?php

namespace App\Http\Controllers\Api;

use App\Actions\StayExtensions\CancelStayExtension;
use App\Actions\StayExtensions\CreateStayExtension;
use App\Actions\StayExtensions\UpdateStayExtension;
use App\Exceptions\BusinessRuleBroken;
use App\Http\Controllers\Controller;
use App\Http\Requests\Reservations\StoreStayExtensionRequest;
use App\Models\Reservation;
use App\Models\StayExtension;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Demandes de prolongation cote client.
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

    public function store(StoreStayExtensionRequest $request, string $id, CreateStayExtension $createStayExtension): JsonResponse
    {
        $reservation = Reservation::where('user_id', $request->user()->id)->findOrFail($id);

        try {
            $extension = $createStayExtension->handle($reservation, $request->validated('new_check_out'));
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Votre demande de prolongation a été envoyée. Vous serez prévenu dès sa validation.',
            'extension' => $extension->fresh(),
        ], 201);
    }

    public function update(StoreStayExtensionRequest $request, string $id, UpdateStayExtension $updateStayExtension): JsonResponse
    {
        $extension = StayExtension::where('user_id', $request->user()->id)->findOrFail($id);

        try {
            $updated = $updateStayExtension->handle($extension, $request->validated('new_check_out'));
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Votre demande de prolongation a été modifiée. L\'équipe du Manoir en est informée.',
            'extension' => $updated->fresh(),
        ]);
    }

    public function cancel(Request $request, string $id, CancelStayExtension $cancelStayExtension): JsonResponse
    {
        $extension = StayExtension::where('user_id', $request->user()->id)->findOrFail($id);

        try {
            $cancelled = $cancelStayExtension->handle($extension);
        } catch (BusinessRuleBroken $refusal) {
            return $this->refusal($refusal);
        }

        return response()->json([
            'message' => 'Votre demande de prolongation est annulée.',
            'extension' => $cancelled->fresh(),
        ]);
    }
}
