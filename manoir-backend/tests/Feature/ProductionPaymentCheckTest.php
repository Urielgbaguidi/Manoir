<?php

namespace Tests\Feature;

use App\Contracts\Services\PaymentProviders;
use App\Exceptions\PaymentProviderMustExist;
use Mockery\MockInterface;
use Tests\Fixtures\FakePaymentProvider;
use Tests\Fixtures\FakePaymentProviders;
use Tests\TestCase;

/** Un mode test oublie arrete le deploiement. */
class ProductionPaymentCheckTest extends TestCase
{
    public function test_un_prestataire_en_mode_reel_est_accepte(): void
    {
        $this->app->instance(PaymentProviders::class, new FakePaymentProviders(new FakePaymentProvider('fedapay')));

        $this->artisan('payments:check-production')->assertSuccessful();
    }

    public function test_un_mode_test_arrete_le_deploiement(): void
    {
        $prestataire = new FakePaymentProvider('fedapay');
        $prestataire->testMoney = true;
        $this->app->instance(PaymentProviders::class, new FakePaymentProviders($prestataire));

        $this->artisan('payments:check-production')->expectsOutputToContain('fedapay')->assertFailed();
    }

    public function test_un_prestataire_inconnu_arrete_le_deploiement(): void
    {
        $this->mock(PaymentProviders::class, function (MockInterface $providers): void {
            $providers->expects('current')->andThrow(new PaymentProviderMustExist);
        });

        $this->artisan('payments:check-production')->expectsOutputToContain('PAYMENT_PROVIDER')->assertFailed();
    }
}
