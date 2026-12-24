<?php

namespace App\Console\Commands;

use App\Services\Payments\ProductionPaymentCheck;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * A lancer avant chaque mise en production : le code de sortie 1 arrete le
 * deploiement. Lecture seule, aucun appel au prestataire, aucune cle affichee.
 */
#[Signature('payments:check-production')]
#[Description('Verifie que les paiements sont prets pour la production (mode reel, cles, webhook).')]
class CheckProductionPayments extends Command
{
    public function handle(ProductionPaymentCheck $check): int
    {
        $problems = $check->problems();

        if ($problems === []) {
            $this->info('Paiements prêts pour la production.');

            return self::SUCCESS;
        }

        $this->error('Paiements non prêts pour la production :');

        foreach ($problems as $problem) {
            $this->line("- {$problem}");
        }

        return self::FAILURE;
    }
}
