<?php

namespace Tests\Unit\Services;

use App\Exceptions\PaymentProviderMustExist;
use App\Services\PaymentProviders\FedaPayPaymentProvider;
use App\Services\PaymentProviders\FeexPayPaymentProvider;
use App\Services\PaymentProviders\KkiapayPaymentProvider;
use App\Services\PaymentProviders\MonerooPaymentProvider;
use App\Services\PaymentProviders\ProductionPaymentProviders;
use Tests\TestCase;

class ProductionPaymentProvidersTest extends TestCase
{
    private function registre(): ProductionPaymentProviders
    {
        return new ProductionPaymentProviders(new MonerooPaymentProvider, new FedaPayPaymentProvider, new KkiapayPaymentProvider, new FeexPayPaymentProvider);
    }

    public function test_le_reglage_choisit_le_prestataire_des_nouveaux_paiements(): void
    {
        config(['payments.provider' => 'fedapay']);

        $this->assertInstanceOf(FedaPayPaymentProvider::class, $this->registre()->current());
        // Un paiement garde celui qui l'a ouvert.
        $this->assertInstanceOf(FeexPayPaymentProvider::class, $this->registre()->for('feexpay'));
        $this->assertNull($this->registre()->for('ancien'));
    }

    public function test_un_prestataire_inconnu_est_refuse(): void
    {
        config(['payments.provider' => 'inconnu']);

        $this->expectException(PaymentProviderMustExist::class);

        $this->registre()->current();
    }
}
