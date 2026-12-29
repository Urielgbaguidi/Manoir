<?php

declare(strict_types=1);

namespace App\Actions\StayExtensions;

use App\Actions\StayExtensions\Concerns\ComputesExtensionTerms;
use App\Exceptions\BusinessRuleBroken;
use App\Exceptions\ExtensionMustBeOpen;
use App\Exceptions\StayMustAllowExtension;
use App\Models\Reservation;
use App\Models\StayExtension;
use App\Services\Notifications\RequestMailer;
use Illuminate\Support\Facades\DB;

/**
 * Modification de la date demandee, tant que l'administration n'a pas traite
 * la demande. Le prix est recalcule et l'administration prevenue.
 */
final readonly class UpdateStayExtension
{
    use ComputesExtensionTerms;

    public function __construct(private RequestMailer $mailer) {}

    /**
     * @throws BusinessRuleBroken
     */
    public function handle(StayExtension $extension, string $newCheckOut): StayExtension
    {
        $updated = DB::transaction(function () use ($extension, $newCheckOut): StayExtension {
            $reservation = Reservation::whereKey($extension->reservation_id)->with('room')->lockForUpdate()->firstOrFail();

            // Statut relu sous verrou : l'administration a pu traiter la
            // demande entre-temps.
            $locked = StayExtension::whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== StayExtension::STATUS_PENDING) {
                throw new ExtensionMustBeOpen('Seule une demande de prolongation encore en attente de validation peut être modifiée.');
            }

            if ($refusal = $reservation->stayExtensionRefusal(except: $locked)) {
                throw new StayMustAllowExtension($refusal);
            }

            $locked->update($this->terms($reservation, $newCheckOut));

            return $locked;
        }, attempts: 3);

        if ($updated->wasChanged('requested_check_out')) {
            $this->mailer->extensionRequestUpdated($updated);
        }

        return $updated;
    }
}
