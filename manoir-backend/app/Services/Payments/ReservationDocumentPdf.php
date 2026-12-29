<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\Reservation;
use App\Services\DocumentLogo;
use Barryvdh\DomPDF\Facade\Pdf;
use Symfony\Component\HttpFoundation\Response;

/**
 * Documents PDF d'une reservation : bon de reservation, factures d'acompte et
 * de sejour (ancien parcours) et bon d'annulation. Le Bon de Sejour emis apres
 * paiement est rendu par StayVoucherPdf.
 */
class ReservationDocumentPdf
{
    public const TYPE_BOOKING = 'booking';

    public const TYPE_DEPOSIT = 'deposit';

    public const TYPE_STAY = 'stay';

    public const TYPE_CANCELLATION = 'cancellation';

    /** Une facture n'existe qu'une fois numerotee et son paiement confirme. */
    public function isAvailable(Reservation $reservation, string $type): bool
    {
        return ! in_array($type, [self::TYPE_DEPOSIT, self::TYPE_STAY], true)
            || ($this->payment($reservation, $type) !== null && filled($this->number($reservation, $type)));
    }

    public function download(Reservation $reservation, string $type): Response
    {
        $payment = $this->payment($reservation, $type);
        $number = (string) $this->number($reservation, $type);
        $isDeposit = in_array($type, [self::TYPE_BOOKING, self::TYPE_DEPOSIT], true);
        $isCancellation = $type === self::TYPE_CANCELLATION;

        $amount = match (true) {
            $isCancellation => (int) ($reservation->cancellation_refund_amount ?? 0),
            $isDeposit => (int) ($reservation->deposit_amount ?? $reservation->total_price ?? $payment?->amount ?? 0),
            default => (int) ($reservation->stay_amount ?? $payment?->amount ?? 0),
        };
        $nights = $reservation->nightsCount();
        $unitPrice = match (true) {
            $isCancellation => (int) ($reservation->deposit_daily_rate ?? 0),
            $isDeposit => (int) ($reservation->deposit_daily_rate ?: $amount),
            default => (int) round($amount / $nights),
        };
        $quantity = match (true) {
            $isCancellation => (int) ($reservation->cancellation_consumed_days ?? 0),
            $isDeposit && $unitPrice > 0 => max(1, (int) round($amount / $unitPrice)),
            default => $nights,
        };

        $pdf = Pdf::loadView('invoices.reservation', [
            'reservation' => $reservation,
            'payment' => $payment,
            'invoiceNumber' => $number,
            'invoiceDate' => $payment?->paid_at
                ?: match ($type) {
                    self::TYPE_DEPOSIT => $reservation->paid_at,
                    self::TYPE_STAY => $reservation->stay_paid_at,
                    self::TYPE_CANCELLATION => $reservation->cancelled_at,
                    default => $reservation->created_at,
                }
                ?: now(),
            'title' => match ($type) {
                self::TYPE_DEPOSIT => "Facture d'acompte",
                self::TYPE_STAY => 'Facture de séjour',
                self::TYPE_CANCELLATION => 'Bon d’annulation',
                default => 'Bon de réservation',
            },
            'object' => match (true) {
                $isCancellation => 'Annulation de réservation',
                $isDeposit => 'Acompte de réservation',
                default => 'Location appartement',
            },
            'designation' => $isCancellation ? 'Remboursement' : 'Location',
            'quantityLabel' => match (true) {
                $isCancellation => 'Jours consommés',
                $isDeposit => 'Nombre de jours',
                default => 'Nombre de nuits',
            },
            'quantity' => $quantity,
            'unitPrice' => $unitPrice,
            'amount' => $amount,
            'roomLabel' => $this->roomLabel($reservation),
            'logoDataUri' => DocumentLogo::dataUri(),
        ])->setPaper('a4', 'portrait');

        return $pdf->download('Document-'.preg_replace('/[^A-Za-z0-9_-]/', '-', $number).'.pdf');
    }

    /** Paiement confirme que la facture justifie ; aucun pour un bon. */
    private function payment(Reservation $reservation, string $type): ?Payment
    {
        return in_array($type, [self::TYPE_DEPOSIT, self::TYPE_STAY], true)
            ? $reservation->payments->first(
                fn (Payment $payment) => $payment->payment_type === $type && $payment->status === Payment::STATUS_SUCCESS
            )
            : null;
    }

    private function number(Reservation $reservation, string $type): ?string
    {
        $suffix = $reservation->created_at->format('Y').'-'.str_pad((string) $reservation->id, 5, '0', STR_PAD_LEFT);

        return match ($type) {
            self::TYPE_DEPOSIT => $reservation->deposit_invoice_number ?: $this->payment($reservation, $type)?->invoice_number,
            self::TYPE_STAY => $reservation->stay_invoice_number ?: $this->payment($reservation, $type)?->invoice_number,
            self::TYPE_CANCELLATION => $reservation->cancellation_document_number ?: "ANN-{$suffix}",
            default => "BON-RES-{$suffix}",
        };
    }

    private function roomLabel(Reservation $reservation): string
    {
        $room = $reservation->room;

        if ($room?->apartment_number) {
            return "Appartement N°{$room->apartment_number}";
        }

        return match ($reservation->category_type ?: $room?->type) {
            'vip' => $room?->name ?: 'VIP',
            'deux_chambres' => '2 Chambres',
            'une_chambre' => '1 Chambre',
            default => $room->name ?? 'Appartement',
        };
    }
}
