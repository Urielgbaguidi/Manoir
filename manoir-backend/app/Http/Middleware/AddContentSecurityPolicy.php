<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Spatie\Csp\AddCspHeaders;

/**
 * CSP a nonce des pages HTML servies par Laravel (groupe `web`).
 *
 * Le nonce est tire avant le rendu et partage avec Vite, pour que les balises
 * de `@vite` portent le meme que l'en-tete et que `@cspNonce`. L'API garde la
 * politique plus stricte de SecurityHeaders.
 */
class AddContentSecurityPolicy extends AddCspHeaders
{
    public function handle(Request $request, Closure $next, ?string $customPreset = null): mixed
    {
        if (config('csp.nonce_enabled')) {
            Vite::useCspNonce(app('csp-nonce'));
        }

        return parent::handle($request, $next, $customPreset);
    }
}
