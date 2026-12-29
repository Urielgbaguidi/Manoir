<?php

namespace App\Services\Payments;

use App\Models\StayExtension;
use App\Models\StayVoucher;
use App\Services\DocumentLogo;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rendu PDF d'un Bon de Sejour (« Recu de paiement », au modele du recu
 * papier du Manoir), partage par le telechargement depuis l'espace client et
 * le lien signe du mail de confirmation de paiement.
 *
 * La facture du sejour est cumulative : chaque prolongation payee y ajoute
 * une ligne et son montant au total.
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

        $roomLabel = $room?->apartment_number
            ? 'Appartement N°'.$room->apartment_number
            : ($room?->name ?? 'Appartement');

        if ($extension) {
            // Ancien parcours : bon propre a une prolongation.
            $lines = [$this->line('Prolongation', $roomLabel, (int) $extension->nights, (int) $extension->price_per_night, (int) $voucher->amount)];
            $periodStart = $extension->previous_check_out;
            $periodEnd = $extension->requested_check_out;
        } else {
            $extensions = $this->mergedExtensions($voucher);
            $periodStart = $reservation->check_in;
            $initialEnd = $reservation->initialCheckOut();
            $initialNights = max(1, (int) $periodStart->diffInDays($initialEnd));
            $initialAmount = (int) ($voucher->payment->amount ?? $voucher->amount);

            $lines = [
                $this->line('Location', $roomLabel, $initialNights, (int) round($initialAmount / $initialNights), $initialAmount),
                ...$extensions->map(fn (StayExtension $paid) => $this->line(
                    'Prolongation',
                    'du '.$paid->previous_check_out->format('d/m/Y').' au '.$paid->requested_check_out->format('d/m/Y'),
                    (int) $paid->nights,
                    (int) $paid->price_per_night,
                    (int) $paid->amount,
                )),
            ];
            $periodEnd = $extensions->last()->requested_check_out ?? $initialEnd;
        }

        $quantity = array_sum(array_column($lines, 'quantity'));

        return Pdf::loadView('invoices.reservation', [
            'reservation' => $reservation,
            'payment' => $voucher->payment,
            'invoiceNumber' => $voucher->number,
            'invoiceDate' => $voucher->issued_at,
            'title' => 'Reçu de paiement',
            'object' => $extension ? 'Prolongation de séjour' : 'Location appartement',
            'periodStart' => $periodStart,
            'periodEnd' => $periodEnd,
            'quantityLabel' => 'Nombre de nuits',
            'quantity' => $quantity,
            'lines' => $lines,
            'amount' => array_sum(array_column($lines, 'amount')),
            'roomLabel' => $roomLabel,
            'logoDataUri' => DocumentLogo::dataUri(),
        ])->setPaper('a4', 'portrait')->output();
    }

    public function download(StayVoucher $voucher): Response
    {
        return response($this->render($voucher), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="'.$this->filename($voucher).'"',
        ]);
    }

    private function filename(StayVoucher $voucher): string
    {
        return 'Recu-de-paiement-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $voucher->number).'.pdf';
    }

    /**
     * Prolongations payees ajoutees a la facture du sejour, dans l'ordre du
     * sejour. Celles qui ont leur propre bon (ancien parcours) n'y sont pas.
     *
     * @return Collection<int, StayExtension>
     */
    private function mergedExtensions(StayVoucher $voucher): Collection
    {
        return StayExtension::query()
            ->where('reservation_id', $voucher->reservation_id)
            ->where('status', StayExtension::STATUS_PAID)
            ->whereDoesntHave('voucher')
            ->orderBy('previous_check_out')
            ->get();
    }

    /**
     * @return array{designation: string, detail: string, quantity: int, unit_price: int, amount: int}
     */
    private function line(string $designation, string $detail, int $quantity, int $unitPrice, int $amount): array
    {
        return [
            'designation' => $designation,
            'detail' => $detail,
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'amount' => $amount,
        ];
    }
}
