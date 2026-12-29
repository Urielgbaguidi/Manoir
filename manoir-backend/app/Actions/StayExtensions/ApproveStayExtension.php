<?php

declare(strict_types=1);

namespace App\Actions\StayExtensions;

use App\Exceptions\ApartmentMustBeFree;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\DepartureMustBeUnchanged;
use App\Exceptions\ExtensionMustBeOpen;
use App\Exceptions\StayMustBeActive;
use App\Models\Room;
use App\Models\StayExtension;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Validation d'une prolongation par l'administration : les nuits sont retenues
 * et le paiement s'ouvre.
 */
final readonly class ApproveStayExtension
{
    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(StayExtension $extension, ?string $adminNotes = null): StayExtension
    {
        $roomId = $extension->reservation->room_id;

        DB::transaction(function () use ($extension, $adminNotes, $roomId): void {
            // Les verrous passent avant toute autre lecture : sinon MySQL
            // controlerait la disponibilite sur l'etat de la base d'avant
            // l'attente, sans voir la validation qui vient de se terminer.
            Room::whereKey($roomId)->lockForUpdate()->first();

            $locked = StayExtension::whereKey($extension->id)->lockForUpdate()->firstOrFail();
            $reservation = $locked->reservation;

            if ($locked->status !== StayExtension::STATUS_PENDING) {
                throw new ExtensionMustBeOpen;
            }

            if (! in_array($reservation->status, ['CONFIRMEE', 'SEJOUR_PAYE'], true)) {
                throw new StayMustBeActive;
            }

            // Le depart a pu changer depuis la demande (autre prolongation).
            if (! $reservation->check_out->isSameDay($locked->previous_check_out)) {
                throw new DepartureMustBeUnchanged;
            }

            if (! $reservation->room->isAvailableForDates(
                $locked->previous_check_out->toDateString(),
                $locked->requested_check_out->toDateString(),
                $reservation->id
            )) {
                throw new ApartmentMustBeFree('L\'appartement n\'est plus disponible sur les nuits demandées.');
            }

            $locked->update([
                'status' => StayExtension::STATUS_AWAITING_PAYMENT,
                'admin_notes' => $adminNotes,
                'approved_at' => now(),
                'processed_at' => now(),
                // Le client est sur place : le delai de paiement ne depasse
                // pas la fin de son sejour actuel.
                'payment_deadline' => now()
                    ->addHours(max(1, (int) config('booking.hold_hours', 12)))
                    ->min($locked->previous_check_out->copy()->endOfDay()),
            ]);
        }, attempts: 3);

        $approved = $extension->fresh(['reservation.user', 'reservation.room']);
        $amount = number_format((int) $approved->amount, 0, ',', ' ');

        ReservationNotificationService::sendOnce(
            $approved->reservation,
            'extension_approved_'.$approved->id,
            "Votre prolongation jusqu’au {$approved->requested_check_out->format('d/m/Y')} est validée. Réglez {$amount} FCFA dans votre espace client avant le {$approved->payment_deadline->format('d/m/Y à H:i')}."
        );

        $this->mailer->extensionApproved($approved);

        return $approved;
    }
}
