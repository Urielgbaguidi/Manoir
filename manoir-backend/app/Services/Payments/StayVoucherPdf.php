<?php

namespace App\Services\Payments;

use App\Models\StayVoucher;
use Barryvdh\DomPDF\Facade\Pdf;

/**
 * Rendu PDF d'un Bon de Sejour (« Recu de paiement », au modele du recu
 * papier du Manoir), partage par le telechargement depuis l'espace client et
 * le lien signe du mail de confirmation de paiement.
 */
class StayVoucherPdf
{
    /**
     * Contenu binaire du PDF.
     */
    public function render(StayVoucher $voucher): string
    {
        $voucher->loadMissing(['reservation.user', 'reservation.room', 'payment', 'stayExtension']);

        $reservation = $voucher->reservation;
        $extension = $voucher->stayExtension;
        $room = $reservation->room;

        if ($extension) {
            $quantity = (int) $extension->nights;
            $unitPrice = (int) $extension->price_per_night;
            $periodStart = $extension->previous_check_out;
            $periodEnd = $extension->requested_check_out;
        } else {
            $quantity = max(1, (int) $reservation->check_in->diffInDays($reservation->check_out));
            $unitPrice = (int) round($voucher->amount / $quantity);
            $periodStart = $reservation->check_in;
            $periodEnd = $reservation->check_out;
        }

        $roomLabel = $room?->apartment_number
            ? 'Appartement N°'.$room->apartment_number
            : ($room?->name ?? 'Appartement');

        return Pdf::loadView('invoices.reservation', [
            'reservation' => $reservation,
            'payment' => $voucher->payment,
            'invoiceNumber' => $voucher->number,
            'invoiceDate' => $voucher->issued_at,
            'title' => 'Reçu de paiement',
            'object' => $extension ? 'Prolongation de séjour' : 'Location appartement',
            'designation' => $extension ? 'Prolongation' : 'Location',
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'quantityLabel' => 'Nombre de nuits',
            'quantity' => $quantity,
            'unitPrice' => $unitPrice,
            'amount' => (int) $voucher->amount,
            'roomLabel' => $roomLabel,
            'logoDataUri' => $this->logoDataUri(),
        ])->setPaper('a4', 'portrait')->output();
    }

    public function filename(StayVoucher $voucher): string
    {
        return 'Recu-de-paiement-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $voucher->number).'.pdf';
    }

    private function logoDataUri(): ?string
    {
        $path = resource_path('images/logo.jpg');

        return is_readable($path)
            ? 'data:image/jpeg;base64,'.base64_encode((string) file_get_contents($path))
            : null;
    }
}
