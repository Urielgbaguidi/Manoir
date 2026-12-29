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
 * Refus d'une prolongation par l'administration, avec un motif envoye au client.
 */
final readonly class RejectStayExtension
{
    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(StayExtension $extension, string $reason): StayExtension
    {
        DB::transaction(function () use ($extension, $reason): void {
            // Statut relu sous verrou : un paiement a pu etre confirme entre-temps.
            $locked = StayExtension::whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if (! in_array($locked->status, StayExtension::OPEN_STATUSES, true)) {
                throw new ExtensionMustBeOpen;
            }

            if ($locked->payments()->whereIn('status', ['pending', 'success'])->exists()) {
                throw new PaymentMustSettleFirst('Un paiement est en cours pour cette prolongation : elle ne peut pas être refusée.');
            }

            $locked->update([
                'status' => StayExtension::STATUS_REJECTED,
                'admin_notes' => $reason,
                'processed_at' => now(),
            ]);
        }, attempts: 3);

        $rejected = $extension->fresh(['reservation.user', 'reservation.room']);

        ReservationNotificationService::sendOnce(
            $rejected->reservation,
            'extension_rejected_'.$rejected->id,
            "Votre demande de prolongation du séjour #{$rejected->reservation_id} a été refusée. Motif : {$reason}."
        );

        $this->mailer->extensionRejected($rejected);

        return $rejected;
    }
}
