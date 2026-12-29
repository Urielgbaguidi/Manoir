<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Le depart n'a pas change depuis la demande de prolongation. */
final class DepartureMustBeUnchanged extends BusinessRuleBroken
{
    protected $message = 'La date de départ du séjour a changé depuis la demande : elle doit être refaite.';
}
