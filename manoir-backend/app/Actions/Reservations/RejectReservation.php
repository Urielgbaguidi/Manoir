<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\DemandMustBeOpen;
use App\Exceptions\PaymentMustSettleFirst;
use App\Models\Reservation;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Refus d'une demande par l'administration, avec un motif envoye au client.
 */
final readonly class RejectReservation
{
    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(Reservation $reservation, string $reason): Reservation
    {
        DB::transaction(function () use ($reservation, $reason): void {
            // Statut relu sous verrou : un paiement a pu etre confirme entre-temps.
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, ['EN_ATTENTE', 'VALIDEE_PAIEMENT_REQUIS', 'PAIEMENT_EN_COURS'], true)) {
                throw new DemandMustBeOpen('Cette demande ne peut plus être refusée.');
            }

            $hasPaymentInProgress = $locked->payments()
                ->whereIn('status', ['pending', 'success'])
                ->where('created_at', '>', now()->subMinutes(30))
                ->exists();

            if ($hasPaymentInProgress || $locked->isPaymentBeingConfirmed()) {
                throw new PaymentMustSettleFirst('Un paiement est en cours pour cette demande : elle ne peut pas être refusée pour le moment.');
            }

            $locked->update([
                'status' => 'REFUSEE',
                'admin_notes' => $reason,
            ]);
        }, attempts: 3);

        $rejected = $reservation->fresh(['room', 'user', 'payments']);

        $this->mailer->reservationRejected($rejected);

        ReservationNotificationService::sendOnce(
            $rejected,
            'reservation_rejected',
            "Votre demande de réservation #{$rejected->id} a été refusée. Motif : {$reason}."
        );

        return $rejected;
    }
}
