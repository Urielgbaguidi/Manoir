<?php

namespace App\Http\Middleware;

use App\Services\CalendarSyncService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Relit Google Agenda avant de repondre sur une disponibilite.
 *
 * `calendar.fresh:N` accepte une lecture faite il y a moins de N secondes ;
 * `calendar.fresh:0`, pour les decisions (demande, validation, paiement), lit
 * toujours l'agenda. Sans parametre : GOOGLE_CALENDAR_LIVE_SECONDS.
 * `calendar.fresh:differe`, pour les pages du catalogue, affiche la derniere
 * lecture connue et relit l'agenda une fois la reponse envoyee.
 *
 * La synchronisation complete (agendas iCal, ecritures a rattraper) ne part
 * qu'apres l'envoi de la reponse : le visiteur ne l'attend pas.
 */
class RefreshCalendarIfStale
{
    private const DIFFERE = 'differe';

    public function __construct(private CalendarSyncService $sync) {}

    public function handle(Request $request, Closure $next, ?string $ageMax = null): Response
    {
        $ageParDefaut = (int) config('calendar_sync.live.max_age', 60);

        if ($ageMax !== self::DIFFERE) {
            $this->sync->actualiser($ageMax === null ? $ageParDefaut : (int) $ageMax);
        }

        // Programme avant de traiter la requete : la reponse part d'abord,
        // le travail differe s'execute ensuite.
        $this->sync->synchroniserSiObsolete();

        if ($ageMax === self::DIFFERE) {
            $this->sync->actualiserApresReponse($ageParDefaut);
        }

        return $this->annoncerTaille($next($request));
    }

    /**
     * Sans PHP-FPM (`php artisan serve`), la connexion reste ouverte jusqu'a la
     * fin du travail differe. La taille annoncee permet au navigateur d'utiliser
     * la reponse sans attendre cette fermeture.
     */
    private function annoncerTaille(Response $response): Response
    {
        $contenu = $response->getContent();

        if (is_string($contenu) && ! ini_get('zlib.output_compression')) {
            $response->headers->set('Content-Length', (string) strlen($contenu));
        }

        return $response;
    }
}
