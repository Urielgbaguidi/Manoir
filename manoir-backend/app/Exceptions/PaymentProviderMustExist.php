<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

/** PAYMENT_PROVIDER designe un prestataire que le site connait. */
final class PaymentProviderMustExist extends RuntimeException
{
    protected $message = 'PAYMENT_PROVIDER doit valoir moneroo, fedapay, kkiapay ou feexpay.';
}
