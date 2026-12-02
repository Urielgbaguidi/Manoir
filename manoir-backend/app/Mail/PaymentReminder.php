<?php

namespace App\Mail;

use App\Models\Reservation;

/**
 * Rappel envoye quand il reste moins de 2 heures pour payer un sejour valide.
 */
class PaymentReminder extends ManoirNotificationMail
{
    public function __construct(public Reservation $reservation)
    {
        $reservation->loadMissing(['user', 'room']);
        $amount = number_format($reservation->amountDue(), 0, ',', ' ').' FCFA';

        parent::__construct(
            mailSubject: "Rappel de paiement pour votre réservation {$reservation->reference()}",
            title: 'Votre paiement est attendu',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: [
                'Votre séjour du '.$reservation->check_in->format('d/m/Y').' au '.$reservation->check_out->format('d/m/Y').' est validé, mais nous n\'avons pas encore reçu votre paiement.',
            ],
            highlight: [
                'label' => 'Montant à régler',
                'value' => $amount,
                'note' => $reservation->payment_deadline
                    ? 'Avant le '.$reservation->payment_deadline->format('d/m/Y à H:i').', sinon l\'appartement sera remis à la location.'
                    : null,
            ],
            preheader: 'Montant à régler : '.$amount,
            actionUrl: rtrim((string) config('app.frontend_url'), '/').'/espace-client/reservations?reservation='.$reservation->id,
            actionLabel: 'Payer mon séjour',
        );
    }
}
