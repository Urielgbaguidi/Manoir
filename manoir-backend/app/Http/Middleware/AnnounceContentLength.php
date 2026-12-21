<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Annonce la taille de chaque reponse de l'API.
 *
 * Sans PHP-FPM (`php artisan serve`), la connexion reste ouverte jusqu'a la fin
 * du travail differe (mails, Google Agenda). La taille annoncee permet au
 * navigateur d'utiliser la reponse sans attendre cette fermeture.
 */
class AnnounceContentLength
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $content = $response->getContent();

        if (is_string($content) && $content !== '' && ! ini_get('zlib.output_compression')) {
            $response->headers->set('Content-Length', (string) strlen($content));
        }

        return $response;
    }
}
