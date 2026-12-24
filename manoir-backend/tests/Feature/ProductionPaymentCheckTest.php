<?php

namespace Tests\Feature;

use App\Services\Payments\PaymentService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Un mode test oublie ne doit jamais atteindre la production. */
class ProductionPaymentCheckTest extends TestCase
{
    /** @return array<string, array{string, array<string, mixed>}> */
    public static function reglagesReels(): array
    {
        return [
            'moneroo' => ['moneroo', ['moneroo.sandbox' => false, 'moneroo.secret_key' => 'cle', 'moneroo.webhook_secret' => 'secret']],
            'fedapay' => ['fedapay', ['fedapay.environment' => 'live', 'fedapay.public_key' => 'pk_live_x', 'fedapay.secret_key' => 'sk_live_x', 'fedapay.webhook_secret' => 'secret']],
            'kkiapay' => ['kkiapay', ['kkiapay.sandbox' => false, 'kkiapay.public_key' => 'publique', 'kkiapay.private_key' => 'pk_x', 'kkiapay.secret' => 'sk_x', 'kkiapay.webhook_secret' => 'secret']],
            'feexpay' => ['feexpay', ['feexpay.mode' => 'LIVE', 'feexpay.api_key' => 'fp_x', 'feexpay.shop_id' => 'boutique', 'feexpay.webhook_secret' => 'secret']],
        ];
    }

    /** @return array<string, array{string, array<string, mixed>}> */
    public static function reglagesDeTest(): array
    {
        return [
            'moneroo sandbox' => ['moneroo', ['moneroo.sandbox' => true]],
            'fedapay sandbox' => ['fedapay', ['fedapay.environment' => 'sandbox', 'fedapay.public_key' => 'pk_sandbox_x', 'fedapay.secret_key' => 'sk_sandbox_x']],
            'kkiapay sandbox' => ['kkiapay', ['kkiapay.sandbox' => true]],
            'kkiapay cle de test' => ['kkiapay', ['kkiapay.private_key' => 'tpk_x']],
            'feexpay sandbox' => ['feexpay', ['feexpay.mode' => 'SANDBOX']],
            'feexpay cle de test' => ['feexpay', ['feexpay.api_key' => 'test_key_x']],
        ];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('reglagesReels')]
    public function test_un_prestataire_en_mode_reel_est_accepte_en_production(string $provider, array $settings): void
    {
        $this->useProvider($provider);
        $this->app['env'] = 'production';

        $this->artisan('payments:check-production')->assertSuccessful();
        $this->assertTrue($this->app->make(PaymentService::class)->isAvailable());
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('reglagesDeTest')]
    public function test_un_mode_test_bloque_les_paiements_en_production(string $provider, array $settings): void
    {
        $this->useProvider($provider, $settings);

        $this->artisan('payments:check-production')->assertFailed();
        $this->assertTrue($this->app->make(PaymentService::class)->isAvailable(), 'Le mode test reste utilisable en developpement.');

        $this->app['env'] = 'production';
        $this->assertFalse($this->app->make(PaymentService::class)->isAvailable());
    }

    public function test_un_secret_de_webhook_absent_arrete_le_deploiement(): void
    {
        $this->useProvider('moneroo', ['moneroo.webhook_secret' => null]);

        $this->artisan('payments:check-production')
            ->expectsOutputToContain('moneroo.webhook_secret')
            ->assertFailed();
    }

    public function test_un_prestataire_inconnu_arrete_le_deploiement(): void
    {
        config(['payments.provider' => 'inconnu']);

        $this->artisan('payments:check-production')->assertFailed();
    }

    /** @param array<string, mixed> $overrides */
    private function useProvider(string $provider, array $overrides = []): void
    {
        config(['payments.provider' => $provider, ...self::reglagesReels()[$provider][1], ...$overrides]);
    }
}
