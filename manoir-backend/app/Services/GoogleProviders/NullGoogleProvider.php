<?php

declare(strict_types=1);

namespace App\Services\GoogleProviders;

use App\Contracts\Services\GoogleProvider;

/** Sans Google : aucune identite n'est reconnue. */
final readonly class NullGoogleProvider implements GoogleProvider
{
    public function identityFromCredential(string $credential): ?array
    {
        return null;
    }

    public function identityFromCode(string $code): ?array
    {
        return null;
    }
}
