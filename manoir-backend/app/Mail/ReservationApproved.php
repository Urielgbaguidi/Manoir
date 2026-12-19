<?php

namespace App\Mail;

use App\Models\Reservation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ReservationApproved extends Mailable
{
    use Queueable, SerializesModels;

    public Reservation $reservation;

    public function __construct(Reservation $reservation)
    {
        $reservation->loadMissing(['user', 'room']);
        $this->reservation = $reservation;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Votre demande a été acceptée - Le Manoir',
        );
    }

    public function content(): Content
    {
        $label = $this->formatApartmentLabel();
        $deposit = number_format((int) $this->reservation->deposit_amount, 0, ',', ' ');
        $stay = number_format((int) $this->reservation->stay_amount, 0, ',', ' ');

        return new Content(
            htmlString: "
                <h2>Votre demande a été acceptée</h2>
                <p>Bonjour {$this->reservation->user->name},</p>
                <p>Votre demande pour <strong>{$label}</strong> a été acceptée.</p>
                <ul>
                    <li>Arrivée : {$this->reservation->check_in}</li>
                    <li>Départ : {$this->reservation->check_out}</li>
                    <li>Acompte à régler : {$deposit} FCFA</li>
                    <li>Montant du séjour : {$stay} FCFA</li>
                </ul>
                <p>Autorisation de payer valable 24h depuis la validation.</p>
                <p>Connectez-vous à votre espace client pour régler l'acompte et confirmer définitivement votre réservation.</p>
                <p>L'équipe du Manoir</p>
            ",
        );
    }

    private function formatApartmentLabel(): string
    {
        $room = $this->reservation->room;

        if (! $room) {
            return (string) $this->reservation->category_type;
        }

        $label = match ($this->reservation->category_type ?: $room->type) {
            'vip' => $room->name,
            'deux_chambres' => '2 Chambres',
            'une_chambre' => '1 Chambre',
            default => $room->name,
        };

        return $room->apartment_number
            ? "Appartement N°{$room->apartment_number} — {$label}"
            : $room->name;
    }
}
