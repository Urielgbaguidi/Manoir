<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Une demande deja traitee ne change plus. */
final class DemandMustBeOpen extends BusinessRuleBroken
{
    protected $message = 'Cette demande ne peut plus être modifiée.';
}
