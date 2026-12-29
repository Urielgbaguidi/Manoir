<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

trait ReadsRawHeaders
{
    /**
     * En-tetes d'un envoi serveur a serveur, noms en minuscules.
     *
     * @return array<string, string>
     */
    private function headers(Request $request): array
    {
        return array_map(fn (array $values): string => (string) ($values[0] ?? ''), $request->headers->all());
    }
}
