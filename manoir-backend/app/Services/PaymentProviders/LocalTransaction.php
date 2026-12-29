<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Models\Payment;
use App\Services\Payments\ProviderTransaction;

/** Transaction du paiement local, deduite du paiement lui-meme. */
final readonly class LocalTransaction implements ProviderTransaction
{
    public function __construct(private ?Payment $payment) {}

    public function reachedProvider(): bool
    {
        return true;
    }

    public function found(): bool
    {
        return $this->payment !== null;
    }

    public function status(): ?string
    {
        return match (true) {
            $this->payment === null => null,
            $this->payment->submittedAt() !== null => 'SUCCESSFUL',
            default => 'PENDING',
        };
    }

    public function amount(): ?int
    {
        return $this->payment === null ? null : (int) $this->payment->amount;
    }

    public function paymentReference(): ?string
    {
        return $this->payment?->transaction_id;
    }

    public function channel(): ?string
    {
        return null;
    }

    public function failureMessage(): ?string
    {
        return null;
    }
}
