<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Conditions de Reservation::stayExtensionRefusal(), qui donne le message. */
final class StayMustAllowExtension extends BusinessRuleBroken
{
    protected $message = 'Ce séjour ne peut pas être prolongé.';
}
