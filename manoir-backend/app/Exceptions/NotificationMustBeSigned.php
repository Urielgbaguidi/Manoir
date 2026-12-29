<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Un envoi du prestataire de paiement n'est lu que si sa signature est valide et recente. */
final class NotificationMustBeSigned extends RuntimeException
{
    protected $message = 'Invalid signature.';
}
