<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Une invitation sert une seule fois, avant son expiration. */
final class InvitationMustBeValid extends BusinessRuleBroken
{
    protected $message = 'Cette invitation est invalide ou a expiré. Demandez-en une nouvelle au super administrateur.';
}
