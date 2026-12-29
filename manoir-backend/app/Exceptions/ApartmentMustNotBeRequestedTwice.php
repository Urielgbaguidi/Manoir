<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Models\Reservation;

/** Un client n'a qu'une reservation vivante par appartement. */
final class ApartmentMustNotBeRequestedTwice extends BusinessRuleBroken
{
    public function __construct(public readonly Reservation $existing)
    {
        parent::__construct($existing->duplicateRequestMessage());
    }
}
