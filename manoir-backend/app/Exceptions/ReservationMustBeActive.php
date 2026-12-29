<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Seule une reservation vivante s'annule. */
final class ReservationMustBeActive extends BusinessRuleBroken
{
    protected $message = 'Cette réservation ne peut pas être annulée.';
}
