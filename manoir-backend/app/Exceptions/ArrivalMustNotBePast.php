<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Une arrivee passee ferme l'annulation et la validation. */
final class ArrivalMustNotBePast extends BusinessRuleBroken
{
    protected $message = 'La date d\'arrivée est passée.';
}
