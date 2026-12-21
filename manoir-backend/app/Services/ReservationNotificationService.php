<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Reservation;

class ReservationNotificationService
{
    public static function sendOnce(
        Reservation $reservation,
        string $type,
        string $content,
        array $metadata = []
    ): Notification {
        $notification = Notification::firstOrCreate(
            [
                'user_id' => $reservation->user_id,
                'reservation_id' => $reservation->id,
                'type' => $type,
            ],
            [
                'channel' => 'system',
                'status' => 'sent',
                'content' => $content,
                'metadata' => array_merge(['action_url' => '/reservations'], $metadata),
                'sent_at' => now(),
            ]
        );

        if (! $notification->wasRecentlyCreated) {
            $notification->update([
                'content' => $content,
                'metadata' => array_merge(['action_url' => '/reservations'], $metadata),
            ]);
        }

        return $notification;
    }

    /**
     * Cree les notifications manquantes (sejour termine, delai depasse pendant
     * une visite). Celles qui existent gardent leur texte : il est plus precis,
     * avec l'heure limite de paiement par exemple.
     */
    public static function syncForUser(int $userId): void
    {
        Reservation::where('user_id', $userId)
            ->with('notifications:id,reservation_id,type')
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->each(function (Reservation $reservation) {
                $amount = number_format(
                    (int) ($reservation->status === 'CONFIRMEE' ? $reservation->deposit_amount : $reservation->stay_amount),
                    0,
                    ',',
                    ' '
                );

                match ($reservation->status) {
                    'EN_ATTENTE' => self::createMissing(
                        $reservation,
                        'reservation_submitted',
                        "Votre demande de réservation #{$reservation->id} a bien été envoyée. L’administration va l’examiner."
                    ),
                    'VALIDEE_PAIEMENT_REQUIS' => self::createMissing(
                        $reservation,
                        'reservation_approved',
                        "Votre demande #{$reservation->id} a été validée. Réglez votre séjour ({$amount} FCFA) dans votre espace client avant l’expiration du délai."
                    ),
                    'CONFIRMEE' => self::createMissing(
                        $reservation,
                        'deposit_paid',
                        "Votre acompte de {$amount} FCFA pour la réservation #{$reservation->id} est payé. Votre réservation est maintenant confirmée."
                    ),
                    'SEJOUR_PAYE' => self::createMissing(
                        $reservation,
                        'stay_paid',
                        "Le paiement de votre séjour pour la réservation #{$reservation->id} est confirmé. Votre Bon de Séjour est disponible dans votre espace client."
                    ),
                    'REFUSEE' => self::createMissing(
                        $reservation,
                        'reservation_rejected',
                        "Votre demande de réservation #{$reservation->id} a été refusée. Motif : ".($reservation->admin_notes ?: 'non précisé').'.'
                    ),
                    'EXPIREE' => self::createMissing(
                        $reservation,
                        'reservation_expired',
                        "La réservation #{$reservation->id} a expiré : le séjour n’a pas été payé dans le délai prévu. L’appartement a été remis à disposition."
                    ),
                    'ANNULEE' => self::createMissing(
                        $reservation,
                        'reservation_cancelled',
                        $reservation->cancellationNotice()
                    ),
                    'REMBOURSEE' => self::createMissing(
                        $reservation,
                        'refund_completed',
                        "Le remboursement de votre réservation {$reservation->reference()} a été effectué."
                    ),
                    'LIBEREE' => self::createMissing(
                        $reservation,
                        'stay_released',
                        "Votre séjour lié à la réservation #{$reservation->id} est terminé. Merci d’avoir choisi Le Manoir."
                    ),
                    default => null,
                };

                if ($reservation->extension_status === 'APPROUVEE') {
                    self::createMissing(
                        $reservation,
                        'extension_approved',
                        "Votre demande de prolongation #{$reservation->id} a été acceptée. Votre nouveau départ est prévu le {$reservation->check_out->format('d/m/Y')} et le montant du séjour a été mis à jour."
                    );
                } elseif ($reservation->extension_status === 'REFUSEE') {
                    self::createMissing(
                        $reservation,
                        'extension_rejected',
                        "Votre demande de prolongation #{$reservation->id} a été refusée. Motif : ".($reservation->extension_admin_notes ?: 'non précisé').'.'
                    );
                }
            });
    }

    private static function createMissing(Reservation $reservation, string $type, string $content): void
    {
        if (! $reservation->notifications->contains('type', $type)) {
            self::sendOnce($reservation, $type, $content);
        }
    }
}
