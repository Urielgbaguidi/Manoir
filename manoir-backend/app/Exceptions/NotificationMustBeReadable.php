<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** Un envoi signe doit designer une transaction et son statut. */
final class NotificationMustBeReadable extends RuntimeException
{
    protected $message = 'Invalid payload.';
}
