<?php

namespace App\Services\Payments;

use RuntimeException;

class PaymentProviderNotConfiguredException extends RuntimeException
{
    public function __construct(string $message = 'Le prestataire de paiement n\'est pas configure.')
    {
        parent::__construct($message);
    }
}
