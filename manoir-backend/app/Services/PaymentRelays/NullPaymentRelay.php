<?php

declare(strict_types=1);

namespace App\Services\PaymentRelays;

use App\Contracts\Services\PaymentRelay;
use App\Models\Payment;
use App\Services\Payments\PaymentException;

/** Sans prestataire : aucune fenetre n'a de demande a transmettre. */
final readonly class NullPaymentRelay implements PaymentRelay
{
    public function send(Payment $payment, string $operation, array $input): array
    {
        throw new PaymentException('Ce paiement ne peut plus être envoyé. Actualisez la page.');
    }

    public function status(Payment $payment, string $reference): array
    {
        throw new PaymentException('Transaction introuvable.', 404);
    }
}
