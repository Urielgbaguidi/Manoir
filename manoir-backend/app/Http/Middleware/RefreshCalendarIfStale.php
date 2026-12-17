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
 *
 * La synchronisation complete (agendas iCal, ecritures a rattraper) ne part
 * qu'apres l'envoi de la reponse : le visiteur ne l'attend pas.
 */
class RefreshCalendarIfStale
{
    public function __construct(private CalendarSyncService $sync) {}

    public function handle(Request $request, Closure $next, ?string $ageMax = null): Response
    {
        $this->sync->actualiser((int) ($ageMax ?? config('calendar_sync.live.max_age', 60)));

        // Programme avant de traiter la requete : la reponse part d'abord,
        // le travail differe s'execute ensuite.
        $this->sync->synchroniserSiObsolete();

        return $next($request);
    }
}
