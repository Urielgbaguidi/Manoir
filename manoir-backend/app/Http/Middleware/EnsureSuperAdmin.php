<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fonctions reservees au super administrateur (gestion de l'equipe
 * d'administration). Pour tout autre compte, la route « n'existe pas » (404).
 */
class EnsureSuperAdmin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->user()?->is_super_admin) {
            return response()->json(['message' => 'Page introuvable.'], 404);
        }

        return $next($request);
    }
}
