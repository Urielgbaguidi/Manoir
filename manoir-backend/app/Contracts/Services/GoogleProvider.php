<?php

declare(strict_types=1);

namespace App\Contracts\Services;

/**
 * Connexion avec un compte Google.
 *
 * Une identite n'est rendue que si Google la garantit et a verifie l'adresse.
 *
 * @phpstan-type GoogleIdentity array{sub: string, email: string, name: string|null}
 */
interface GoogleProvider
{
    /**
     * Identite portee par un jeton signe de Google, ou null s'il est refuse.
     *
     * @return GoogleIdentity|null
     */
    public function identityFromCredential(string $credential): ?array;

    /**
     * Identite obtenue en echange d'un code a usage unique, ou null s'il est refuse.
     *
     * @return GoogleIdentity|null
     */
    public function identityFromCode(string $code): ?array;
}
