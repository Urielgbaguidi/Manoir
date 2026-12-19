<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Dialogue avec l'API Google Agenda, en lecture comme en ecriture.
 *
 * L'authentification passe par un compte de service : on signe un jeton JWT
 * avec sa cle privee, Google le troque contre un jeton d'acces. Pas de
 * bibliotheque tierce, il ne s'agit que de quelques appels HTTP.
 */
class GoogleCalendarClient
{
    private const CLE_JETON = 'google-calendar:access-token';

    private const URL_JETON = 'https://oauth2.googleapis.com/token';

    private const URL_BASE = 'https://www.googleapis.com/calendar/v3';

    private const URL_API = self::URL_BASE.'/calendars';

    /** Dans la description d'un agenda cree par le site, suivi du numero. */
    private const REPERE = 'manoir-appartement:';

    /** Au-dela, les evenements ne sont pas lus : une repetition sans fin existe. */
    private const ANNEES_LUES = 3;

    public function estConfigure(): bool
    {
        $fichier = config('calendar_sync.write.credentials');

        return is_string($fichier) && is_file($fichier);
    }

    /**
     * Evenements a venir de plusieurs agendas, lus en parallele.
     *
     * Les evenements marques « Disponible » comptent aussi : c'est la valeur
     * que Google donne par defaut aux evenements sur journee entiere. Pour la
     * meme raison, l'API « freebusy », qui les ignore, n'est pas utilisable.
     *
     * @param  array<int, string>  $agendas  numero d'appartement => identifiant d'agenda
     * @return array<int, array<int, array{uid: string, summary: string, starts_on: CarbonImmutable, ends_on: CarbonImmutable, all_day: bool}>|\Throwable>
     */
    public function evenements(array $agendas, CarbonImmutable $depuis, int $delai): array
    {
        $jeton = $this->jeton($delai);

        if ($jeton === null) {
            return array_map(fn () => new \RuntimeException('Connexion a Google Agenda impossible (compte de service).'), $agendas);
        }

        $resultats = array_fill_keys(array_keys($agendas), []);
        /** @var array<int, string|null> $aLire page suivante de chaque agenda */
        $aLire = array_fill_keys(array_keys($agendas), null);

        while ($aLire !== []) {
            $reponses = Http::pool(fn (Pool $pool) => array_map(
                fn (int $numero) => $pool->as((string) $numero)
                    ->withToken($jeton)
                    ->acceptJson()
                    ->connectTimeout(min(5, $delai))
                    ->timeout($delai)
                    ->get(self::URL_API.'/'.rawurlencode($agendas[$numero]).'/events', array_filter([
                        // Un evenement repete est rendu occurrence par occurrence.
                        'singleEvents' => 'true',
                        'timeMin' => $depuis->toRfc3339String(),
                        'timeMax' => $depuis->addYears(self::ANNEES_LUES)->toRfc3339String(),
                        'maxResults' => 2500,
                        'fields' => 'nextPageToken,items(id,iCalUID,recurringEventId,status,summary,start,end,extendedProperties/private)',
                        'pageToken' => $aLire[$numero],
                    ])),
                array_keys($aLire)
            ));

            foreach (array_keys($aLire) as $numero) {
                $reponse = $reponses[(string) $numero] ?? null;

                if (! $reponse instanceof Response || ! $reponse->successful()) {
                    $resultats[$numero] = $this->erreur($reponse);
                    unset($aLire[$numero]);

                    continue;
                }

                foreach ((array) $reponse->json('items') as $evenement) {
                    if ($lu = $this->lireEvenement((array) $evenement)) {
                        $resultats[$numero][] = $lu;
                    }
                }

                $aLire[$numero] = $reponse->json('nextPageToken');

                if (! $aLire[$numero]) {
                    unset($aLire[$numero]);
                }
            }
        }

        return $resultats;
    }

    /**
     * Agendas deja crees par le site avec ce compte de service.
     *
     * @return array<int, string> numero d'appartement => identifiant d'agenda
     */
    public function agendasCrees(): array
    {
        $crees = [];

        foreach ((array) $this->requete()->get('/users/me/calendarList', ['maxResults' => 250])->throw()->json('items') as $agenda) {
            if (preg_match('/'.self::REPERE.'(\d+)/', (string) ($agenda['description'] ?? ''), $trouve) === 1) {
                $crees[(int) $trouve[1]] = (string) $agenda['id'];
            }
        }

        return $crees;
    }

    /** @return string identifiant du nouvel agenda */
    public function creerAgenda(int $numero): string
    {
        return (string) $this->requete()->post('/calendars', [
            'summary' => "Le Manoir - Appartement {$numero}",
            'description' => "Réservations de l'appartement {$numero}, lues par le site. Ne pas supprimer ce repere : ".self::REPERE.$numero,
            'timeZone' => (string) config('app.timezone'),
        ])->throw()->json('id');
    }

    /**
     * Donne tous les droits sur l'agenda a une adresse, que Google previent par
     * mail. Sans effet si elle les a deja.
     *
     * @return bool vrai si un partage vient d'etre fait
     */
    public function partager(string $agenda, string $email): bool
    {
        $chemin = '/calendars/'.rawurlencode($agenda).'/acl';

        foreach ((array) $this->requete()->get($chemin)->throw()->json('items') as $regle) {
            if (strcasecmp((string) ($regle['scope']['value'] ?? ''), $email) === 0 && ($regle['role'] ?? null) === 'owner') {
                return false;
            }
        }

        $this->requete()->post($chemin, [
            'role' => 'owner',
            'scope' => ['type' => 'user', 'value' => $email],
        ])->throw();

        return true;
    }

    private function requete(): PendingRequest
    {
        $delai = (int) config('calendar_sync.write.timeout', 30);
        $jeton = $this->jeton($delai) ?? throw new \RuntimeException('Connexion a Google Agenda impossible (compte de service).');

        return Http::baseUrl(self::URL_BASE)->withToken($jeton)->acceptJson()->timeout($delai);
    }

    private function erreur(mixed $reponse): \Throwable
    {
        if (! $reponse instanceof Response) {
            return $reponse instanceof \Throwable ? $reponse : new \RuntimeException('Agenda injoignable.');
        }

        // Jeton revoque : le prochain appel en demandera un autre.
        if ($reponse->status() === 401) {
            Cache::forget(self::CLE_JETON);
        }

        return new \RuntimeException(
            $reponse->status() === 404
                ? 'Agenda introuvable : vérifier son ID et le partager avec le compte de service.'
                : "L'API Google Agenda a repondu HTTP {$reponse->status()}.",
            $reponse->status()
        );
    }

    /**
     * Meme forme que IcalParser, avec en plus l'identifiant de l'evenement et,
     * s'il a ete ecrit par CE site, la reservation dont il vient. Un evenement
     * ecrit par une autre installation (developpement, production) reste une
     * occupation exterieure : son numero de reservation n'a aucun sens ici.
     *
     * @param  array<string, mixed>  $evenement
     * @return array{uid: string, summary: string, starts_on: CarbonImmutable, ends_on: CarbonImmutable, all_day: bool, id: string|null, reservation_id: int|null}|null
     */
    private function lireEvenement(array $evenement): ?array
    {
        $debut = $evenement['start']['date'] ?? $evenement['start']['dateTime'] ?? null;
        $fin = $evenement['end']['date'] ?? $evenement['end']['dateTime'] ?? null;
        // Toutes les occurrences d'un evenement repete partagent le meme iCalUID.
        $uid = isset($evenement['recurringEventId'])
            ? ($evenement['id'] ?? null)
            : ($evenement['iCalUID'] ?? $evenement['id'] ?? null);

        if (($evenement['status'] ?? null) === 'cancelled' || ! is_string($uid) || ! is_string($debut)) {
            return null;
        }

        $prive = (array) ($evenement['extendedProperties']['private'] ?? []);
        $jour = fn (string $valeur) => CarbonImmutable::parse($valeur)
            ->setTimezone((string) config('app.timezone'))
            ->startOfDay();
        $journeeEntiere = isset($evenement['start']['date']);
        $debutJour = $journeeEntiere ? CarbonImmutable::parse($debut)->startOfDay() : $jour($debut);
        $finJour = match (true) {
            ! is_string($fin) => $debutJour,
            $journeeEntiere => CarbonImmutable::parse($fin)->startOfDay(),
            default => $jour($fin),
        };

        return [
            'uid' => $uid,
            'summary' => (string) ($evenement['summary'] ?? ''),
            'starts_on' => $debutJour,
            'ends_on' => $finJour->lessThanOrEqualTo($debutJour) ? $debutJour->addDay() : $finJour,
            'all_day' => $journeeEntiere,
            'id' => $evenement['id'] ?? null,
            'reservation_id' => ($prive['manoir_site'] ?? null) === config('app.url')
                ? (int) ($prive['manoir_reservation_id'] ?? 0) ?: null
                : null,
        ];
    }

    /**
     * Appel de l'API. Renvoie le corps decode, un tableau vide si l'evenement
     * vise n'existe plus, ou null en cas d'echec.
     *
     * @param  array<string, mixed>|null  $corps
     * @return array<string, mixed>|null
     */
    public function appeler(string $methode, string $chemin, ?array $corps = null): ?array
    {
        $delai = (int) config('calendar_sync.write.timeout', 30);
        $jeton = $this->jeton($delai);

        if ($jeton === null) {
            return null;
        }

        $url = self::URL_API.'/'.$chemin;

        try {
            $requete = Http::withToken($jeton)
                ->timeout($delai)
                ->acceptJson();

            $reponse = match ($methode) {
                'POST' => $requete->post($url, $corps ?? []),
                'PUT' => $requete->put($url, $corps ?? []),
                'DELETE' => $requete->delete($url),
                default => $requete->get($url),
            };
        } catch (\Throwable $e) {
            Log::warning('Agenda Google injoignable.', ['erreur' => $e->getMessage()]);

            return null;
        }

        // Evenement supprime a la main : 404 ou 410. Une suppression reussie ne
        // renvoie elle non plus aucun contenu.
        $disparu = in_array($reponse->status(), [404, 410], true);

        if (($methode === 'DELETE' && ($reponse->successful() || $disparu)) || ($methode === 'PUT' && $disparu)) {
            return [];
        }

        if ($reponse->failed()) {
            Log::warning('Écriture refusée par Google Agenda.', [
                'methode' => $methode,
                'code' => $reponse->status(),
                'message' => $reponse->json('error.message'),
            ]);

            return null;
        }

        return $reponse->json();
    }

    /**
     * Jeton d'acces OAuth, obtenu en signant un JWT avec la cle du compte de
     * service. Garde en cache : Google le donne pour une heure.
     */
    private function jeton(int $delai): ?string
    {
        $cache = Cache::get(self::CLE_JETON);

        if (is_string($cache) && $cache !== '') {
            return $cache;
        }

        $cle = $this->cle();

        if ($cle === null) {
            return null;
        }

        $base64 = fn (string $donnees) => rtrim(strtr(base64_encode($donnees), '+/', '-_'), '=');
        $emis = time();

        $entete = $base64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $charge = $base64(json_encode([
            'iss' => $cle['client_email'],
            'scope' => 'https://www.googleapis.com/auth/calendar',
            'aud' => self::URL_JETON,
            'iat' => $emis,
            'exp' => $emis + 3600,
        ]));

        if (! openssl_sign($entete.'.'.$charge, $signature, $cle['private_key'], 'sha256')) {
            Log::error('Signature du jeton Google impossible : clé privée illisible.');

            return null;
        }

        try {
            $reponse = Http::asForm()
                ->timeout($delai)
                ->post(self::URL_JETON, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $entete.'.'.$charge.'.'.$base64($signature),
                ]);
        } catch (\Throwable $e) {
            Log::warning('Jeton Google inaccessible.', ['erreur' => $e->getMessage()]);

            return null;
        }

        $jeton = $reponse->json('access_token');

        if (! is_string($jeton) || $jeton === '') {
            Log::error('Google a refuse le compte de service.', [
                'message' => $reponse->json('error_description'),
            ]);

            return null;
        }

        // Une minute de marge : mieux vaut redemander un jeton que d'essuyer un
        // refus au moment ou un client vient de payer.
        $duree = max(60, (int) $reponse->json('expires_in', 3600) - 60);
        Cache::put(self::CLE_JETON, $jeton, $duree);

        return $jeton;
    }

    /**
     * @return array{client_email: string, private_key: string}|null
     */
    private function cle(): ?array
    {
        $fichier = config('calendar_sync.write.credentials');

        if (! is_string($fichier) || ! is_file($fichier)) {
            return null;
        }

        $cle = json_decode((string) file_get_contents($fichier), true);

        if (! is_array($cle) || empty($cle['client_email']) || empty($cle['private_key'])) {
            Log::error('Clé de compte de service Google illisible.', ['fichier' => $fichier]);

            return null;
        }

        return $cle;
    }
}
