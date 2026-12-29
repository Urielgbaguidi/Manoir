<?php

declare(strict_types=1);

namespace App\Contracts\Services;

use App\Exceptions\PaymentProviderMustExist;

/**
 * Prestataires disponibles. `current()` sert aux nouveaux paiements ; un
 * paiement existant garde celui qui l'a ouvert (`for()`).
 */
interface PaymentProviders
{
    /** @throws PaymentProviderMustExist */
    public function current(): PaymentProvider;

    /** Null pour un prestataire qui n'est plus suivi. */
    public function for(string $provider): ?PaymentProvider;
}
