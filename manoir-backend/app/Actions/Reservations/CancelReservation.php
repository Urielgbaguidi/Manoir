<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Exceptions\ArrivalMustNotBePast;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\CancellationMustHaveReason;
use App\Exceptions\PaymentMustSettleFirst;
use App\Exceptions\ReservationMustBeActive;
use App\Exceptions\StayMustNotEndToday;
use App\Models\Reservation;
use App\Models\StayExtension;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use App\Services\StayCalendarPublisher;
use Illuminate\Support\Facades\DB;

/**
 * Annulation par le client. Pour un sejour deja paye, il donne un motif,
 * transmis par mail a l'administration : c'est elle qui traite le
 * remboursement, le site n'en calcule ni n'en promet aucun.
 */
final readonly class CancelReservation
{
    public function __construct(
        private RequestMailer $mailer,
        private StayCalendarPublisher $calendar,
    ) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(Reservation $reservation, ?string $reason = null): Reservation
    {
        $reservation->expireIfPaymentDeadlinePassed();

        $mailClient = DB::transaction(function () use ($reservation, $reason): bool {
            // Statut relu sous verrou : un paiement a pu etre confirme
            // entre-temps, et un sejour paye ne s'annule pas sans motif.
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            $this->refuseIfNotCancellable($locked, $reason);

            // Le client vient d'annuler lui-meme : un mail ne lui apprendrait
            // rien pour une simple demande ou un sejour en cours.
            $mailClient = $locked->status !== 'EN_ATTENTE' && ! $locked->isStayUnderway();

            $locked->update([
                'status' => 'ANNULEE',
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'cancellation_document_number' => 'ANN-'.now()->format('Y').'-'.str_pad((string) $locked->id, 5, '0', STR_PAD_LEFT),
            ]);

            // Une prolongation encore ouverte ne retient plus de nuits.
            $locked->extensions()
                ->whereIn('status', StayExtension::OPEN_STATUSES)
                ->update(['status' => StayExtension::STATUS_CANCELLED, 'processed_at' => now()]);

            return $mailClient;
        }, attempts: 3);

        $cancelled = $reservation->fresh(['room', 'payments', 'user']);

        // L'appartement redevient libre sur le site : il doit l'etre aussi dans
        // l'agenda, sinon la periode resterait barree sans raison.
        $this->calendar->reporterApresReponse($cancelled);

        ReservationNotificationService::sendOnce($cancelled, 'reservation_cancelled', $cancelled->cancellationNotice());

        // Administration alertee, client prevenu s'il y a lieu (envoi apres la reponse).
        $this->mailer->reservationCancelled($cancelled, $mailClient);

        return $cancelled;
    }

    private function refuseIfNotCancellable(Reservation $locked, ?string $reason): void
    {
        if (! in_array($locked->status, Reservation::ACTIVE_STATUSES, true)) {
            throw new ReservationMustBeActive;
        }

        if ($locked->isPaymentBeingConfirmed()) {
            throw new PaymentMustSettleFirst('Un paiement est en cours de confirmation pour cette réservation. Attendez son résultat avant de l\'annuler.');
        }

        if ($reason === null && in_array($locked->status, ['SEJOUR_PAYE', 'CONFIRMEE'], true)) {
            throw new CancellationMustHaveReason;
        }

        // Sejour paye commence (des le jour de l'arrivee) : annulable jusqu'a la
        // veille du depart. Les nuits restantes se liberent et l'administration
        // recoit le motif.
        if ($locked->isStayUnderway()) {
            if (! $locked->check_out->copy()->startOfDay()->greaterThan(now()->startOfDay())) {
                throw new StayMustNotEndToday;
            }

            if ($locked->extensions()->where('status', StayExtension::STATUS_PAYMENT_PROCESSING)->exists()) {
                throw new PaymentMustSettleFirst('Le paiement d\'une prolongation est en cours de confirmation. Attendez son résultat avant d\'annuler votre séjour.');
            }

            return;
        }

        // Une arrivee prevue aujourd'hui reste annulable : le client doit pouvoir
        // se retracter dans la journee, et l'appartement se relouer le soir meme.
        // Seule une date d'arrivee DEPASSEE ferme l'annulation.
        if ($locked->check_in->copy()->startOfDay()->lessThan(now()->startOfDay())) {
            throw new ArrivalMustNotBePast('La date d\'arrivée est passée. Cette réservation ne peut plus être annulée.');
        }
    }
}
