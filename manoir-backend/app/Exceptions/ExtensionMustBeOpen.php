<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Une prolongation deja traitee ne change plus. */
final class ExtensionMustBeOpen extends BusinessRuleBroken
{
    protected $message = 'Cette demande de prolongation a déjà été traitée.';
}
