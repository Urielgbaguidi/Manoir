<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Reservation;
use App\Services\Payments\ReservationDocumentPdf;
use App\Services\Payments\StayVoucherPdf;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ReservationInvoicePdfController extends Controller
{
    public function __construct(
        private readonly ReservationDocumentPdf $documents,
        private readonly StayVoucherPdf $vouchers,
    ) {}

    public function download(Request $request, string $id): Response
    {
        $data = $request->validate([
            'type' => 'required|string|in:booking,deposit,stay-voucher,stay,cancellation',
        ]);

        $reservation = Reservation::with(['user', 'room', 'payments'])
            ->where('user_id', $request->user()->id)
            ->findOrFail($id);

        $documentType = $data['type'];

        // Le Bon de Sejour n'existe qu'apres le paiement : il est genere par
        // PaymentService et rendu par StayVoucherController.
        if ($documentType === 'stay-voucher') {
            $voucher = $reservation->vouchers()->whereNull('stay_extension_id')->first();

            if (! $voucher) {
                abort(422, 'Le Bon de Séjour sera disponible après le paiement de votre séjour.');
            }

            return $this->vouchers->download($voucher);
        }

        if ($documentType === ReservationDocumentPdf::TYPE_CANCELLATION && ! in_array($reservation->status, ['ANNULEE', 'REMBOURSEE'], true)) {
            abort(422, 'Cette réservation n\'est pas annulée.');
        }

        if (! $this->documents->isAvailable($reservation, $documentType)) {
            abort(422, 'Cette facture n’est pas encore disponible.');
        }

        return $this->documents->download($reservation, $documentType);
    }
}
