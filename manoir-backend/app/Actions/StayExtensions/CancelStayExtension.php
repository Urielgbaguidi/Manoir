<?php

declare(strict_types=1);

namespace App\Actions\StayExtensions;

use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\ExtensionMustBeOpen;
use App\Exceptions\PaymentMustSettleFirst;
use App\Models\StayExtension;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Annulation d'une demande de prolongation par le client, tant qu'elle n'est
 * pas payee (en attente de validation ou de paiement). Les nuits retenues se
 * liberent et l'administration est prevenue par mail.
 */
final readonly class CancelStayExtension
{
    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(StayExtension $extension): StayExtension
    {
        StayExtension::expireOverdue();

        $cancelled = DB::transaction(function () use ($extension): StayExtension {
            $locked = StayExtension::whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, StayExtension::OPEN_STATUSES, true)) {
                throw new ExtensionMustBeOpen('Cette demande de prolongation ne peut plus être annulée.');
            }

            if ($locked->isPaymentBeingConfirmed()) {
                throw new PaymentMustSettleFirst('Un paiement est en cours de confirmation pour cette prolongation. Attendez son résultat avant de l\'annuler.');
            }

            $locked->update([
                'status' => StayExtension::STATUS_CANCELLED,
                'processed_at' => now(),
            ]);

            return $locked;
        }, attempts: 3);

        $cancelled->load(['reservation.user', 'reservation.room']);

        ReservationNotificationService::sendOnce(
            $cancelled->reservation,
            'extension_cancelled_'.$cancelled->id,
            "Votre demande de prolongation jusqu’au {$cancelled->requested_check_out->format('d/m/Y')} est annulée. Votre départ reste prévu le {$cancelled->previous_check_out->format('d/m/Y')}."
        );

        $this->mailer->extensionCancelled($cancelled);

        return $cancelled;
    }
}
