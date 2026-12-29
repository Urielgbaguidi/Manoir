<?php

declare(strict_types=1);

namespace App\Exceptions;

/** Ni annulation ni refus tant qu'un paiement attend sa confirmation. */
final class PaymentMustSettleFirst extends BusinessRuleBroken
{
    protected $message = 'Un paiement est en cours de confirmation. Attendez son résultat.';
}
