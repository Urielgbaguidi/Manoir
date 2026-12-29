<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Un sejour commence s'annule jusqu'a la veille du depart. */
final class StayMustNotEndToday extends BusinessRuleBroken
{
    protected $message = 'Votre séjour se termine aujourd\'hui : il ne peut plus être annulé.';
}
