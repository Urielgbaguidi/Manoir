<?php

namespace App\Services\Payments;

/**
 * Le prestataire choisi (PAYMENT_PROVIDER) encaisse-t-il de l'argent reel ?
 *
 * En production, un mode test ferait confirmer des sejours jamais payes :
 * PaymentService refuse alors d'ouvrir un paiement, et la commande
 * `payments:check-production` arrete le deploiement.
 */
class ProductionPaymentCheck
{
    /** Debut des cles de test, par cle de configuration. */
    private const TEST_KEY_PATTERNS = [
        'feexpay.api_key' => '/^test_/i',
        'fedapay.public_key' => '/^pk_sandbox_/i',
        'fedapay.secret_key' => '/^sk_sandbox_/i',
        'kkiapay.private_key' => '/^t[ps]k_/i',
        'kkiapay.secret' => '/^t[ps]k_/i',
    ];

    public function __construct(private readonly PaymentGateways $gateways) {}

    /** Mode test declare, ou cle de test oubliee en mode reel. */
    public function usesTestMode(PaymentGateway $gateway): bool
    {
        return $gateway->isSandbox() || $this->testKeys($gateway) !== [];
    }

    /**
     * Tout ce qui interdit une mise en production. Ne contient jamais la
     * valeur d'une cle.
     *
     * @return list<string>
     */
    public function problems(): array
    {
        try {
            $gateway = $this->gateways->current();
        } catch (PaymentProviderNotConfiguredException $exception) {
            return [$exception->getMessage()];
        }

        $name = $gateway->name();
        $problems = [];

        if ($gateway->isSandbox()) {
            $problems[] = "{$name} est en mode test (sandbox).";
        }

        foreach ($this->testKeys($gateway) as $key) {
            $problems[] = "{$key} contient une clé de test.";
        }

        if (! $gateway->isConfigured()) {
            $problems[] = "Les clés de {$name} sont absentes ou incorrectes.";
        }

        if (blank(config("{$name}.webhook_secret"))) {
            $problems[] = "{$name}.webhook_secret est vide : les confirmations de paiement seraient refusées.";
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function testKeys(PaymentGateway $gateway): array
    {
        return array_values(array_filter(
            array_keys(self::TEST_KEY_PATTERNS),
            fn (string $key): bool => str_starts_with($key, $gateway->name().'.')
                && preg_match(self::TEST_KEY_PATTERNS[$key], (string) config($key)) === 1,
        ));
    }
}
