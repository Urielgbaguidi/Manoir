<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Une invitation cree un compte, elle n'en modifie jamais un. */
final class AccountMustNotExist extends BusinessRuleBroken
{
    protected $message = 'Un compte existe déjà avec cette adresse. Connectez-vous.';
}
