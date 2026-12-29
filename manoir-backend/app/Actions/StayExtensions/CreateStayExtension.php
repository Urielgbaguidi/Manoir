<?php

declare(strict_types=1);

namespace App\Actions\StayExtensions;

use App\Actions\StayExtensions\Concerns\ComputesExtensionTerms;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\StayMustAllowExtension;
use App\Models\Reservation;
use App\Models\StayExtension;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Support\Facades\DB;

/**
 * Demande de prolongation par le client deja sur place. Elle attend la
 * validation de l'administration ; le paiement ne s'ouvre qu'apres.
 */
final readonly class CreateStayExtension
{
    use ComputesExtensionTerms;

    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(Reservation $reservation, string $newCheckOut): StayExtension
    {
        StayExtension::expireOverdue();

        $extension = DB::transaction(function () use ($reservation, $newCheckOut): StayExtension {
            $locked = Reservation::whereKey($reservation->id)->with('room')->lockForUpdate()->firstOrFail();

            if ($refusal = $locked->stayExtensionRefusal()) {
                throw new StayMustAllowExtension($refusal);
            }

            return StayExtension::create([
                'reservation_id' => $locked->id,
                'user_id' => $locked->user_id,
                'status' => StayExtension::STATUS_PENDING,
                ...$this->terms($locked, $newCheckOut),
            ]);
        }, attempts: 3);

        $extension->load('reservation');

        ReservationNotificationService::sendOnce(
            $extension->reservation,
            'extension_requested_'.$extension->id,
            "Votre demande de prolongation du séjour #{$extension->reservation_id} jusqu’au {$extension->requested_check_out->format('d/m/Y')} a été envoyée. Le paiement s’ouvrira après validation par l’équipe du Manoir."
        );

        $this->mailer->newExtensionRequest($extension);

        return $extension;
    }
}
