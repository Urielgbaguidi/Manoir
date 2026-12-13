<?php

namespace App\Mail;

use App\Models\Reservation;

/**
 * Confirmation au client que le remboursement de sa reservation annulee a
 * ete effectue.
 */
class RefundCompleted extends ManoirNotificationMail
{
    public function __construct(public Reservation $reservation)
    {
        $reservation->loadMissing('user');

        parent::__construct(
            mailSubject: "Remboursement effectué pour la réservation {$reservation->reference()}",
            title: 'Votre remboursement est effectué',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: [
                'Le remboursement de votre réservation annulée '.$reservation->reference().' a été effectué.',
                'Nous espérons avoir le plaisir de vous accueillir prochainement.',
            ],
            highlight: [
                'label' => 'Montant remboursé',
                'value' => number_format((int) $reservation->cancellation_refund_amount, 0, ',', ' ').' FCFA',
            ],
        );
    }
}
