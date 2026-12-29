<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Contracts\Services\PaymentProvider;
use App\Contracts\Services\PaymentProviders;

/** Un seul prestataire, qui n'a besoin ni de compte ni du reseau. */
final readonly class LocalPaymentProviders implements PaymentProviders
{
    public function __construct(private LocalPaymentProvider $local) {}

    public function current(): PaymentProvider
    {
        return $this->local;
    }

    public function for(string $provider): ?PaymentProvider
    {
        return $provider === $this->local->name() ? $this->local : null;
    }
}
