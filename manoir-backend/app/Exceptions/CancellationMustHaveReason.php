<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Annuler un sejour paye demande un motif. */
final class CancellationMustHaveReason extends BusinessRuleBroken
{
    protected $message = 'Indiquez le motif de votre annulation.';
}
