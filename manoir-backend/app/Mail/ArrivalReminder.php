<?php

namespace App\Mail;

use App\Models\Reservation;

/**
 * Rappel envoye une seule fois, peu avant l'arrivee d'un sejour paye.
 */
class ArrivalReminder extends ManoirNotificationMail
{
    public function __construct(public Reservation $reservation)
    {
        $reservation->loadMissing(['user', 'room']);
        $arrival = $reservation->check_in->format('d/m/Y');
        $room = $reservation->room;

        parent::__construct(
            mailSubject: "Votre arrivée au Manoir le {$arrival}",
            title: 'Votre séjour approche',
            greeting: 'Bonjour '.$reservation->user->name.',',
            paragraphs: [
                'Nous vous attendons bientôt au Manoir. Votre séjour est déjà réglé, il vous suffit de présenter votre facture à votre arrivée.',
            ],
            details: array_filter([
                'Réservation' => $reservation->reference(),
                'Appartement' => $room?->apartment_number ? "N°{$room->apartment_number} ({$room->name})" : $room?->name,
                'Départ' => $reservation->check_out->format('d/m/Y').' avant '.config('booking.check_out_time'),
                'Adresse' => (string) config('manoir.address'),
            ]),
            highlight: [
                'label' => 'Votre arrivée',
                'value' => $arrival,
                'note' => 'À partir de '.config('booking.check_in_time').'.',
            ],
            preheader: "Arrivée le {$arrival} à partir de ".config('booking.check_in_time'),
            actionUrl: rtrim((string) config('app.frontend_url'), '/').'/espace-client/reservations?reservation='.$reservation->id,
            actionLabel: 'Voir ma réservation',
        );
    }
}
