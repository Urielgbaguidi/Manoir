<?php

namespace App\Services\Payments;

/**
 * Prestataires disponibles. `current()` sert aux nouveaux paiements ; un
 * paiement existant garde celui qui l'a ouvert (`for()`).
 */
class PaymentGateways
{
    /** @var array<string, PaymentGateway> */
    private array $gateways;

    public function __construct(MonerooClient $moneroo, FedaPayClient $fedapay, KkiapayClient $kkiapay, FeexPayClient $feexpay)
    {
        $this->gateways = [
            $moneroo->name() => $moneroo,
            $fedapay->name() => $fedapay,
            $kkiapay->name() => $kkiapay,
            $feexpay->name() => $feexpay,
        ];
    }

    public function current(): PaymentGateway
    {
        return $this->gateways[(string) config('payments.provider')]
            ?? throw new PaymentProviderNotConfiguredException('PAYMENT_PROVIDER doit valoir moneroo, fedapay, kkiapay ou feexpay.');
    }

    /** Null pour un ancien prestataire, qui n'est plus suivi. */
    public function for(string $provider): ?PaymentGateway
    {
        return $this->gateways[$provider] ?? null;
    }
}
