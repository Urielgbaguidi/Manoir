<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Contracts\Services\PaymentProvider;
use App\Contracts\Services\PaymentProviders;
use App\Exceptions\PaymentProviderMustExist;

/** Vrais prestataires ; PAYMENT_PROVIDER choisit celui des nouveaux paiements. */
final readonly class ProductionPaymentProviders implements PaymentProviders
{
    /** @var array<string, PaymentProvider> */
    private array $providers;

    public function __construct(
        MonerooPaymentProvider $moneroo,
        FedaPayPaymentProvider $fedapay,
        KkiapayPaymentProvider $kkiapay,
        FeexPayPaymentProvider $feexpay,
    ) {
        $this->providers = [
            $moneroo->name() => $moneroo,
            $fedapay->name() => $fedapay,
            $kkiapay->name() => $kkiapay,
            $feexpay->name() => $feexpay,
        ];
    }

    public function current(): PaymentProvider
    {
        $provider = config('payments.provider');
        assert(is_string($provider));

        return $this->for($provider) ?? throw new PaymentProviderMustExist;
    }

    public function for(string $provider): ?PaymentProvider
    {
        return $this->providers[$provider] ?? null;
    }
}
