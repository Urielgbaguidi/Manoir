<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Une prolongation porte sur un sejour paye en cours. */
final class StayMustBeActive extends BusinessRuleBroken
{
    protected $message = 'Le séjour lié à cette demande n\'est plus actif.';
}
