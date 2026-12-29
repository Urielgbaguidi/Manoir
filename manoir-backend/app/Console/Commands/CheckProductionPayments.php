<?php

namespace App\Console\Commands;

use App\Contracts\Services\PaymentProviders;
use App\Exceptions\PaymentProviderMustExist;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * A lancer avant chaque mise en production : le code de sortie 1 arrete le
 * deploiement. Lecture seule, aucun appel au prestataire, aucune cle affichee.
 */
#[Signature('payments:check-production')]
#[Description('Verifie que les nouveaux paiements encaissent de l\'argent reel.')]
class CheckProductionPayments extends Command
{
    public function handle(PaymentProviders $providers): int
    {
        try {
            $provider = $providers->current();
        } catch (PaymentProviderMustExist $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($provider->usesTestMoney()) {
            $this->error("Paiements non prêts pour la production : {$provider->name()} est en mode test (sandbox ou clé de test).");

            return self::FAILURE;
        }

        $this->info('Paiements prêts pour la production.');

        return self::SUCCESS;
    }
}
