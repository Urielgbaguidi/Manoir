<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Espace d'administration.
 *
 * Un non-administrateur recoit un 404, comme pour une page qui n'existe pas :
 * la reponse ne revele pas qu'un espace d'administration se trouve ici.
 *
 * Un administrateur sans double authentification doit d'abord l'activer (routes
 * /auth/two-factor) : un mot de passe vole ne suffit donc pas pour entrer.
 */
class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || ! $user->isAdmin()) {
            return response()->json(['message' => 'Page introuvable.'], 404);
        }

        if (! $user->hasTwoFactorEnabled()) {
            return response()->json([
                'message' => 'Activez la double authentification pour accéder à l\'administration.',
                'reason' => 'two_factor_setup_required',
            ], 403);
        }

        return $next($request);
    }
}
