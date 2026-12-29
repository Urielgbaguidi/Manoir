<?php

namespace Tests\Fixtures;

use App\Contracts\Services\PaymentProvider;
use App\Contracts\Services\PaymentProviders;

/** Registre de test. Le premier prestataire recoit les nouveaux paiements. */
final class FakePaymentProviders implements PaymentProviders
{
    /** @var list<PaymentProvider> */
    private array $providers;

    public function __construct(PaymentProvider ...$providers)
    {
        $this->providers = array_values($providers);
    }

    public function current(): PaymentProvider
    {
        return $this->providers[0];
    }

    public function for(string $provider): ?PaymentProvider
    {
        return array_find($this->providers, fn (PaymentProvider $known): bool => $known->name() === $provider);
    }
}
