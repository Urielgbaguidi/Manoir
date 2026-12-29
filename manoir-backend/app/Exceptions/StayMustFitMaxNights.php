<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Un sejour ne depasse pas booking.max_nights nuits. */
final class StayMustFitMaxNights extends BusinessRuleBroken
{
    protected $message = 'La durée du séjour est trop longue.';
}
