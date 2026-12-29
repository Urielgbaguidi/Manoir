<?php

declare(strict_types=1);

namespace App\Services\CalendarProviders;

use App\Contracts\Services\CalendarProvider;
use App\Exceptions\CalendarMustBeShared;
use App\Models\Reservation;
use App\Services\IcalParser;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Google Agenda.
 *
 * - En direct : l'API, avec un compte de service. On signe un jeton JWT avec sa
 *   cle privee, Google le troque contre un jeton d'acces. Pas de bibliotheque
 *   tierce, il ne s'agit que de quelques appels HTTP.
 * - En copie : l'adresse iCal secrete de chaque agenda, que Google met en cache.
 *
 * @phpstan-import-type Occupation from CalendarProvider
 *
 * @phpstan-type Period array{uid: string, summary: string, starts_on: CarbonImmutable, ends_on: CarbonImmutable, all_day: bool}
 */
final readonly class GoogleCalendarProvider implements CalendarProvider
{
    private const TOKEN_CACHE_KEY = 'google-calendar:access-token';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    private const API_URL = 'https://www.googleapis.com/calendar/v3';

    private const UNREACHABLE_MESSAGE = 'Connexion a Google Agenda impossible (compte de service).';

    /** Dans la description d'un agenda cree par le site, suivi du numero. */
    private const APARTMENT_MARK = 'manoir-appartement:';

    /** Au-dela, les evenements ne sont pas lus : une repetition sans fin existe. */
    private const YEARS_READ = 3;

    /**
     * Couleur Google de chaque appartement, proche de celles de l'equipe :
     * rose, orange, jaune, vert, bleu, violet, lavande, gris.
     */
    private const COLORS = [1 => '4', 2 => '6', 3 => '5', 4 => '10', 5 => '9', 6 => '3', 7 => '1', 8 => '8'];

    public function __construct(private IcalParser $parser) {}

    public function liveApartments(): array
    {
        return array_keys($this->configuredCalendars());
    }

    public function copiedApartments(): array
    {
        return array_keys($this->icalUrls());
    }

    /**
     * Les evenements marques « Disponible » comptent aussi : c'est la valeur
     * que Google donne par defaut aux evenements sur journee entiere. Pour la
     * meme raison, l'API « freebusy », qui les ignore, n'est pas utilisable.
     */
    public function occupations(array $apartments, CarbonImmutable $from, bool $visitorIsWaiting = false): array
    {
        $timeout = $visitorIsWaiting
            ? (int) config('calendar_sync.live.timeout', 6)
            : (int) config('calendar_sync.timeout', 30);
        $calendars = array_intersect_key($this->configuredCalendars(), array_flip($apartments));
        $token = $this->accessToken($timeout);

        if ($token === null) {
            return array_map(fn (): RuntimeException => new RuntimeException(self::UNREACHABLE_MESSAGE), $calendars);
        }

        $results = array_fill_keys(array_keys($calendars), []);
        /** @var array<int, string|null> $toRead page suivante de chaque agenda */
        $toRead = array_fill_keys(array_keys($calendars), null);

        while ($toRead !== []) {
            $responses = Http::pool(fn (Pool $pool): array => array_map(
                fn (int $apartment) => $pool->as((string) $apartment)
                    ->withToken($token)
                    ->acceptJson()
                    ->connectTimeout(min(5, $timeout))
                    ->timeout($timeout)
                    ->get(self::API_URL.$this->eventsPath($calendars[$apartment]), array_filter([
                        // Un evenement repete est rendu occurrence par occurrence.
                        'singleEvents' => 'true',
                        'timeMin' => $from->toRfc3339String(),
                        'timeMax' => $from->addYears(self::YEARS_READ)->toRfc3339String(),
                        'maxResults' => 2500,
                        'fields' => 'nextPageToken,items(id,iCalUID,recurringEventId,status,summary,start,end,extendedProperties/private)',
                        'pageToken' => $toRead[$apartment],
                    ])),
                array_keys($toRead)
            ));

            foreach (array_keys($toRead) as $apartment) {
                $response = $responses[(string) $apartment] ?? null;

                if (! $response instanceof Response || ! $response->successful()) {
                    $results[$apartment] = $this->readingError($response);
                    unset($toRead[$apartment]);

                    continue;
                }

                foreach ((array) $response->json('items') as $event) {
                    if ($occupation = $this->readEvent((array) $event)) {
                        $results[$apartment][] = $occupation;
                    }
                }

                $toRead[$apartment] = $response->json('nextPageToken');

                if (! $toRead[$apartment]) {
                    unset($toRead[$apartment]);
                }
            }
        }

        return $results;
    }

    /**
     * Les agendas sont telecharges EN PARALLELE. Enchaines, ils prenaient neuf
     * secondes ; ensemble, le temps se resume au plus lent.
     */
    public function copiedOccupations(array $apartments): array
    {
        $timeout = (int) config('calendar_sync.timeout', 30);
        $urls = array_intersect_key($this->icalUrls(), array_flip($apartments));

        $responses = Http::pool(fn (Pool $pool): array => array_map(
            fn (int $apartment) => $pool->as((string) $apartment)->timeout($timeout)->get($urls[$apartment]),
            array_keys($urls)
        ));

        $results = [];

        foreach (array_keys($urls) as $apartment) {
            $response = $responses[(string) $apartment] ?? null;

            $results[$apartment] = $response instanceof Response && $response->successful()
                ? $this->readIcal($response->body())
                : $this->icalError($response);
        }

        return $results;
    }

    public function generalOccupations(): array
    {
        $url = config('calendar_sync.general');

        if (! is_string($url) || $url === '') {
            return [];
        }

        $response = Http::timeout((int) config('calendar_sync.timeout', 30))->get($url);

        if (! $response->successful()) {
            throw new RuntimeException("L'agenda general a repondu HTTP {$response->status()}.");
        }

        return $this->readIcal($response->body());
    }

    public function publish(Reservation $reservation): ?array
    {
        $calendar = $this->configuredCalendars()[(int) $reservation->room?->apartment_number] ?? null;

        if ($calendar === null || ! $this->writingIsEnabled()) {
            return null;
        }

        $path = $this->eventsPath($calendar);
        $event = $this->eventPayload($reservation);
        $existing = $reservation->google_event_id;

        // Un evenement deja publie est modifie, pas duplique : une prolongation
        // de sejour doit deplacer la date de fin, pas creer un second blocage.
        $answer = $existing
            ? $this->write('PUT', $path.'/'.rawurlencode($existing), $event)
            : $this->write('POST', $path, $event);

        // Evenement supprime a la main dans l'agenda entre-temps : on le recree
        // plutot que de laisser la reservation sans trace. Une simple panne
        // (null) ne recree rien : l'ancien evenement resterait en double, pris
        // ensuite pour une occupation exterieure.
        if ($existing && $answer === []) {
            $answer = $this->write('POST', $path, $event);
        }

        if (! is_string($answer['id'] ?? null)) {
            return null;
        }

        return ['event_id' => $answer['id'], 'uid' => $answer['iCalUID'] ?? null];
    }

    public function remove(int $apartment, string $eventId): bool
    {
        $calendar = $this->configuredCalendars()[$apartment] ?? null;

        return $calendar !== null
            && $this->writingIsEnabled()
            && $this->write('DELETE', $this->eventsPath($calendar).'/'.rawurlencode($eventId)) !== null;
    }

    /** Agendas configures, puis ceux que le site a deja crees avec ce compte de service. */
    public function calendars(): array
    {
        $created = [];

        foreach ((array) $this->manage(fn (PendingRequest $http) => $http->get('/users/me/calendarList', ['maxResults' => 250]))->json('items') as $calendar) {
            if (preg_match('/'.self::APARTMENT_MARK.'(\d+)/', (string) ($calendar['description'] ?? ''), $found) === 1) {
                $created[(int) $found[1]] = (string) $calendar['id'];
            }
        }

        return $this->configuredCalendars() + $created;
    }

    public function createCalendar(int $apartment): string
    {
        return (string) $this->manage(fn (PendingRequest $http) => $http->post('/calendars', [
            'summary' => "Le Manoir - Appartement {$apartment}",
            'description' => "Réservations de l'appartement {$apartment}, lues par le site. Ne pas supprimer ce repere : ".self::APARTMENT_MARK.$apartment,
            'timeZone' => (string) config('app.timezone'),
        ]))->json('id');
    }

    /** Fichier relu par config/calendar_sync.php. */
    public function rememberCalendars(array $calendars): void
    {
        $file = config('calendar_sync.write.calendars_file');
        assert(is_string($file));

        ksort($calendars);

        file_put_contents(
            $file,
            json_encode($calendars, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT),
            LOCK_EX
        );
    }

    /** Donne tous les droits sur l'agenda a l'adresse, que Google previent par mail. */
    public function shareCalendar(string $calendar, string $email): bool
    {
        $path = '/calendars/'.rawurlencode($calendar).'/acl';

        foreach ((array) $this->manage(fn (PendingRequest $http) => $http->get($path))->json('items') as $rule) {
            if (strcasecmp((string) ($rule['scope']['value'] ?? ''), $email) === 0 && ($rule['role'] ?? null) === 'owner') {
                return false;
            }
        }

        $this->manage(fn (PendingRequest $http) => $http->post($path, [
            'role' => 'owner',
            'scope' => ['type' => 'user', 'value' => $email],
        ]));

        return true;
    }

    /**
     * @return array<int, string> numero d'appartement => identifiant d'agenda
     */
    private function configuredCalendars(): array
    {
        return (array) config('calendar_sync.write.calendars', []);
    }

    /**
     * @return array<int, string> numero d'appartement => adresse iCal secrete
     */
    private function icalUrls(): array
    {
        return (array) config('calendar_sync.apartments', []);
    }

    private function writingIsEnabled(): bool
    {
        return (bool) config('calendar_sync.write.enabled', true);
    }

    private function eventsPath(string $calendar): string
    {
        return '/calendars/'.rawurlencode($calendar).'/events';
    }

    private function readingError(mixed $response): Throwable
    {
        if (! $response instanceof Response) {
            return $response instanceof Throwable ? $response : new RuntimeException('Agenda injoignable.');
        }

        // Jeton revoque : le prochain appel en demandera un autre.
        if ($response->status() === 401) {
            Cache::forget(self::TOKEN_CACHE_KEY);
        }

        return $response->status() === 404
            ? new CalendarMustBeShared
            : new RuntimeException("L'API Google Agenda a repondu HTTP {$response->status()}.");
    }

    private function icalError(mixed $response): Throwable
    {
        return match (true) {
            // Une panne reseau revient sous forme d'exception, pas de reponse.
            $response instanceof Throwable => $response,
            $response instanceof Response => new RuntimeException("L'agenda a repondu HTTP {$response->status()}."),
            default => new RuntimeException('Agenda injoignable.'),
        };
    }

    /**
     * @return list<Occupation>
     */
    private function readIcal(string $ics): array
    {
        return array_values(array_map(fn (array $event): array => $this->occupation($event), $this->parser->parse($ics)));
    }

    /**
     * Un evenement ecrit par une autre installation du site (developpement,
     * production) reste une occupation exterieure : son numero de reservation
     * n'a aucun sens ici.
     *
     * @param  array<string, mixed>  $event
     * @return Occupation|null
     */
    private function readEvent(array $event): ?array
    {
        $start = $event['start']['date'] ?? $event['start']['dateTime'] ?? null;
        $end = $event['end']['date'] ?? $event['end']['dateTime'] ?? null;
        // Toutes les occurrences d'un evenement repete partagent le meme iCalUID.
        $uid = isset($event['recurringEventId'])
            ? ($event['id'] ?? null)
            : ($event['iCalUID'] ?? $event['id'] ?? null);

        if (($event['status'] ?? null) === 'cancelled' || ! is_string($uid) || ! is_string($start)) {
            return null;
        }

        $private = (array) ($event['extendedProperties']['private'] ?? []);
        $allDay = isset($event['start']['date']);
        $day = fn (string $value): CarbonImmutable => $allDay
            ? CarbonImmutable::parse($value)->startOfDay()
            : CarbonImmutable::parse($value)->setTimezone((string) config('app.timezone'))->startOfDay();
        $startsOn = $day($start);
        $endsOn = is_string($end) ? $day($end) : $startsOn;

        return $this->occupation(
            [
                'uid' => $uid,
                'summary' => (string) ($event['summary'] ?? ''),
                'starts_on' => $startsOn,
                'ends_on' => $endsOn->lessThanOrEqualTo($startsOn) ? $startsOn->addDay() : $endsOn,
                'all_day' => $allDay,
            ],
            $event['id'] ?? null,
            ($private['manoir_site'] ?? null) === config('app.url')
                ? (int) ($private['manoir_reservation_id'] ?? 0) ?: null
                : null,
        );
    }

    /**
     * Le jour de depart est marque occupe dans l'agenda, alors que le site
     * libere cette nuit-la : on retire donc un jour. Un evenement avec des
     * heures finit deja le jour du depart.
     *
     * @param  Period  $period
     * @return Occupation
     */
    private function occupation(array $period, ?string $eventId = null, ?int $reservationId = null): array
    {
        $checkIn = $period['starts_on'];
        $checkOut = $period['all_day'] && $this->marksCheckOutDay()
            ? $period['ends_on']->subDay()
            : $period['ends_on'];

        return [
            'uid' => $period['uid'],
            'summary' => $period['summary'],
            'check_in' => $checkIn,
            // Un evenement d'une seule journee ne libere rien : on garde au
            // minimum une nuit pour ne pas produire un blocage vide.
            'check_out' => $checkOut->lessThanOrEqualTo($checkIn) ? $checkIn->addDay() : $checkOut,
            'event_id' => $eventId,
            'reservation_id' => $reservationId,
        ];
    }

    private function marksCheckOutDay(): bool
    {
        return (bool) config('calendar_sync.checkout_day_is_marked_occupied', true);
    }

    /**
     * Titre proche de ceux que l'equipe ecrit a la main : « Réservation de
     * l'appartement 3 du 15/12/2026 au 20/12/2026 (5 nuitées) pour Awa Doe :
     * 150 000 FCFA payé / 100% ».
     */
    private function eventTitle(Reservation $reservation, CarbonImmutable $checkIn, CarbonImmutable $checkOut): string
    {
        $nights = max(1, (int) $checkIn->diffInDays($checkOut));
        $total = (int) ($reservation->stay_amount ?: $reservation->total_price);
        // CONFIRMEE : ancien parcours, seul l'acompte est verse.
        $paid = $reservation->status === 'CONFIRMEE' ? (int) $reservation->deposit_amount : $total;

        return sprintf(
            'Réservation de l\'appartement %d du %s au %s (%d nuitée%s) pour %s : %s FCFA payé / %d%%',
            $reservation->room?->apartment_number,
            $checkIn->format('d/m/Y'),
            $checkOut->format('d/m/Y'),
            $nights,
            $nights > 1 ? 's' : '',
            $reservation->user?->name ?: 'Client',
            number_format($paid, 0, ',', ' '),
            $total > 0 ? round($paid / $total * 100) : 0
        );
    }

    /**
     * Corps de l'evenement, dans la convention de dates de la maison.
     *
     * @return array<string, mixed>
     */
    private function eventPayload(Reservation $reservation): array
    {
        $checkIn = CarbonImmutable::parse($reservation->check_in)->startOfDay();
        $checkOut = CarbonImmutable::parse($reservation->check_out)->startOfDay();

        // `end.date` est exclusif chez Google. Pour que l'agenda affiche le jour
        // du depart comme occupe — la convention suivie a la main dans les
        // agendas du Manoir, et celle que la lecture defait ensuite — il faut
        // pousser la borne d'un jour de plus.
        $end = $this->marksCheckOutDay() ? $checkOut->addDay() : $checkOut;

        if ($end->lessThanOrEqualTo($checkIn)) {
            $end = $checkIn->addDay();
        }

        $client = $reservation->user;

        $details = array_filter([
            'Réservation #'.$reservation->id.' (site web)',
            $client?->name ? 'Client : '.$client->name : null,
            $client?->phone ? 'Téléphone : '.$client->phone : null,
            $client?->email ? 'Email : '.$client->email : null,
            $reservation->guests ? 'Personnes : '.$reservation->guests : null,
            'Arrivée : '.$checkIn->format('d/m/Y').' - Départ : '.$checkOut->format('d/m/Y'),
            $reservation->special_requests ? 'Demandes : '.$reservation->special_requests : null,
        ]);

        return [
            'summary' => mb_substr($this->eventTitle($reservation, $checkIn, $checkOut), 0, 200),
            'colorId' => self::COLORS[$reservation->room?->apartment_number] ?? null,
            'description' => implode("\n", $details),
            'start' => ['date' => $checkIn->toDateString()],
            'end' => ['date' => $end->toDateString()],
            // Repere lisible par une machine : meme si quelqu'un renomme
            // l'evenement dans l'agenda, on sait qu'il vient du site.
            'extendedProperties' => [
                'private' => [
                    'manoir_reservation_id' => (string) $reservation->id,
                    'manoir_site' => (string) config('app.url'),
                ],
            ],
        ];
    }

    private function writeTimeout(): int
    {
        return (int) config('calendar_sync.write.timeout', 30);
    }

    /**
     * Gestion des agendas eux-memes : un refus de Google arrete tout.
     *
     * @param  callable(PendingRequest): Response  $call
     *
     * @throws RuntimeException
     */
    private function manage(callable $call): Response
    {
        $token = $this->accessToken($this->writeTimeout()) ?? throw new RuntimeException(self::UNREACHABLE_MESSAGE);

        try {
            return $call(Http::baseUrl(self::API_URL)->withToken($token)->acceptJson()->timeout($this->writeTimeout()))->throw();
        } catch (RequestException $exception) {
            throw new RuntimeException(
                'Google a refuse : '.($exception->response->json('error.message') ?? 'HTTP '.$exception->response->status()),
                previous: $exception
            );
        }
    }

    /**
     * Ecriture d'un evenement. Renvoie le corps decode, un tableau vide si
     * l'evenement vise n'existe plus, ou null en cas d'echec : une panne de
     * Google ne fait jamais echouer une reservation payee.
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null
     */
    private function write(string $method, string $path, array $body = []): ?array
    {
        $timeout = $this->writeTimeout();
        $token = $this->accessToken($timeout);

        if ($token === null) {
            return null;
        }

        try {
            $http = Http::baseUrl(self::API_URL)->withToken($token)->timeout($timeout)->acceptJson();

            $response = match ($method) {
                'POST' => $http->post($path, $body),
                'PUT' => $http->put($path, $body),
                'DELETE' => $http->delete($path),
            };
        } catch (Throwable $exception) {
            Log::warning('Agenda Google injoignable.', ['erreur' => $exception->getMessage()]);

            return null;
        }

        // Evenement supprime a la main : 404 ou 410. Une suppression reussie ne
        // renvoie elle non plus aucun contenu.
        $gone = in_array($response->status(), [404, 410], true);

        if (($method === 'DELETE' && ($response->successful() || $gone)) || ($method === 'PUT' && $gone)) {
            return [];
        }

        if ($response->failed()) {
            Log::warning('Écriture refusée par Google Agenda.', [
                'methode' => $method,
                'code' => $response->status(),
                'message' => $response->json('error.message'),
            ]);

            return null;
        }

        return $response->json();
    }

    /**
     * Jeton d'acces OAuth, obtenu en signant un JWT avec la cle du compte de
     * service. Garde en cache : Google le donne pour une heure.
     */
    private function accessToken(int $timeout): ?string
    {
        $cached = Cache::get(self::TOKEN_CACHE_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $key = $this->serviceAccountKey();

        if ($key === null) {
            return null;
        }

        $base64 = fn (string $data): string => rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
        $issuedAt = time();

        $header = $base64((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $claims = $base64((string) json_encode([
            'iss' => $key['client_email'],
            'scope' => 'https://www.googleapis.com/auth/calendar',
            'aud' => self::TOKEN_URL,
            'iat' => $issuedAt,
            'exp' => $issuedAt + 3600,
        ]));

        if (! openssl_sign($header.'.'.$claims, $signature, $key['private_key'], 'sha256')) {
            Log::error('Signature du jeton Google impossible : clé privée illisible.');

            return null;
        }

        try {
            $response = Http::asForm()
                ->timeout($timeout)
                ->post(self::TOKEN_URL, [
                    'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                    'assertion' => $header.'.'.$claims.'.'.$base64($signature),
                ]);
        } catch (Throwable $exception) {
            Log::warning('Jeton Google inaccessible.', ['erreur' => $exception->getMessage()]);

            return null;
        }

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            Log::error('Google a refuse le compte de service.', [
                'message' => $response->json('error_description'),
            ]);

            return null;
        }

        // Une minute de marge : mieux vaut redemander un jeton que d'essuyer un
        // refus au moment ou un client vient de payer.
        Cache::put(self::TOKEN_CACHE_KEY, $token, max(60, (int) $response->json('expires_in', 3600) - 60));

        return $token;
    }

    /**
     * @return array{client_email: string, private_key: string}|null
     */
    private function serviceAccountKey(): ?array
    {
        $file = config('calendar_sync.write.credentials');
        assert(is_string($file));

        $key = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;

        if (! is_array($key) || empty($key['client_email']) || empty($key['private_key'])) {
            Log::error('Clé de compte de service Google absente ou illisible.', ['fichier' => $file]);

            return null;
        }

        return $key;
    }
}
