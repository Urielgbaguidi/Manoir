<?php

namespace Tests\Fixtures;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\User;

trait UnsavedPayment
{
    /**
     * Paiement de 30 000 FCFA d'Awa Kone Diallo, sans base de donnees.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function payment(string $provider, array $attributes = []): Payment
    {
        $user = (new User)->forceFill(['name' => 'Awa Kone Diallo', 'email' => 'awa@example.com', 'phone' => '+2290197000000']);
        $reservation = (new Reservation)->forceFill(['id' => 42, 'created_at' => '2026-09-01 10:00:00'])->setRelation('user', $user);

        return (new Payment)->forceFill([
            'id' => 7,
            'reservation_id' => 42,
            'provider' => $provider,
            'transaction_id' => 'MANOIR42ABC',
            'status' => Payment::STATUS_PENDING,
            'amount' => 30000,
            ...$attributes,
        ])->setRelation('reservation', $reservation);
    }
}
