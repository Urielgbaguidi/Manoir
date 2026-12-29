<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Models\StayVoucher;
use App\Services\Payments\StayVoucherPdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bons de Sejour : generes uniquement apres un paiement confirme, et
 * telechargeables en PDF par le client proprietaire.
 */
class StayVoucherController extends Controller
{
    public function __construct(private readonly StayVoucherPdf $pdf) {}

    public function index(Request $request, string $id): JsonResponse
    {
        $reservation = Reservation::where('user_id', $request->user()->id)->findOrFail($id);

        return response()->json([
            'vouchers' => $reservation->vouchers()->with('stayExtension')->get(),
        ]);
    }

    public function download(Request $request, string $voucherId): Response
    {
        $voucher = StayVoucher::with(['reservation.user', 'reservation.room', 'payment', 'stayExtension'])
            ->whereHas('reservation', fn ($query) => $query->where('user_id', $request->user()->id))
            ->findOrFail($voucherId);

        return $this->pdf->download($voucher);
    }

    /**
     * Telechargement depuis le mail (URL signee, verifiee par le middleware
     * `signed` : sans signature valide ou apres expiration, 403).
     */
    public function signedDownload(string $voucherId): Response
    {
        return $this->pdf->download(StayVoucher::findOrFail($voucherId));
    }
}
