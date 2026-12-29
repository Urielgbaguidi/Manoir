<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Une prolongation repousse le depart actuel. */
final class DepartureMustBeLater extends BusinessRuleBroken
{
    protected $message = 'La nouvelle date de départ doit être postérieure à la date de départ actuelle.';
}
