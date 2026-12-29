<?php

namespace Tests\Unit\Services;

use App\Exceptions\CalendarMustBeShared;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\CalendarProviders\GoogleCalendarProvider;
use App\Services\IcalParser;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/** Google Agenda : les reponses sont simulees, le compte du Manoir ne sert jamais. */
class GoogleCalendarProviderTest extends TestCase
{
    private const API = 'www.googleapis.com/*';

    private const ICAL = 'https://calendar.google.com/ical/appart7/private-x/basic.ics';

    private string $dossier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dossier = storage_path('framework/testing/agenda-'.getmypid());
        @mkdir($this->dossier, 0777, true);
        file_put_contents($this->dossier.'/compte.json', json_encode([
            'client_email' => 'test@exemple.iam.gserviceaccount.com',
            'private_key' => file_get_contents(base_path('tests/Fixtures/google-test-private-key.pem')),
        ]));

        config([
            'calendar_sync.write.enabled' => true,
            'calendar_sync.write.credentials' => $this->dossier.'/compte.json',
            'calendar_sync.write.calendars' => [1 => 'appart1@group.calendar.google.com', 2 => 'appart2@group.calendar.google.com'],
            'calendar_sync.write.calendars_file' => $this->dossier.'/agendas.json',
            'calendar_sync.apartments' => [7 => self::ICAL],
            'calendar_sync.general' => null,
            'calendar_sync.checkout_day_is_marked_occupied' => true,
        ]);
        Cache::flush();
        Cache::put('google-calendar:access-token', 'jeton-de-test', 3600);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dossier.'/*') ?: []);
        @rmdir($this->dossier);

        parent::tearDown();
    }

    private function google(): GoogleCalendarProvider
    {
        return new GoogleCalendarProvider(new IcalParser);
    }

    private function reservation(array $attributes = []): Reservation
    {
        $reservation = (new Reservation)->forceFill([
            'id' => 42,
            'check_in' => '2026-09-10',
            'check_out' => '2026-09-13',
            'guests' => 2,
            'total_price' => 90000,
            'deposit_amount' => 27000,
            'status' => 'CONFIRMEE',
            ...$attributes,
        ]);
        $reservation->setRelation('room', (new Room)->forceFill(['apartment_number' => 1]));
        $reservation->setRelation('user', (new User)->forceFill(['name' => 'Awa Doe', 'phone' => '+229 01 02 03 04']));

        return $reservation;
    }

    /**
     * @return array<string, mixed>
     */
    private function journees(string $id, string $debut, string $fin): array
    {
        return ['id' => $id, 'iCalUID' => "{$id}@google.com", 'status' => 'confirmed', 'summary' => 'Resa',
            'start' => ['date' => $debut], 'end' => ['date' => $fin]];
    }

    /**
     * @return list<string> « uid arrivee depart » de l'appartement 1
     */
    private function lire(array ...$evenements): array
    {
        Http::fake([self::API => Http::response(['items' => $evenements])]);

        return $this->resumer($this->google()->occupations([1], CarbonImmutable::parse('2026-09-01'))[1]);
    }

    private function resumer(array $occupations): array
    {
        return array_map(
            fn (array $o): string => "{$o['uid']} {$o['check_in']->toDateString()} {$o['check_out']->toDateString()}",
            $occupations
        );
    }

    public function test_le_jour_du_depart_marque_occupe_est_rendu_libre(): void
    {
        // « Du 10 au 12 » est saisi 10 -> 13, fin exclusive.
        $this->assertSame(['e1@google.com 2026-09-10 2026-09-12'], $this->lire($this->journees('e1', '2026-09-10', '2026-09-13')));
    }

    public function test_un_evenement_avec_des_heures_garde_la_derniere_nuit(): void
    {
        $this->assertSame(['h1@google.com 2026-09-10 2026-09-13'], $this->lire([
            'id' => 'h1', 'iCalUID' => 'h1@google.com',
            'start' => ['dateTime' => '2026-09-10T14:00:00+01:00'], 'end' => ['dateTime' => '2026-09-13T11:00:00+01:00'],
        ]));
    }

    public function test_chaque_occurrence_d_un_evenement_repete_a_son_identifiant(): void
    {
        $this->assertSame(['r_1 2026-09-10 2026-09-11', 'r_2 2026-09-17 2026-09-18'], $this->lire(
            ['id' => 'r_1', 'recurringEventId' => 'r'] + $this->journees('r', '2026-09-10', '2026-09-12'),
            ['id' => 'r_2', 'recurringEventId' => 'r'] + $this->journees('r', '2026-09-17', '2026-09-19'),
        ));
    }

    public function test_un_evenement_annule_est_ignore(): void
    {
        $this->assertSame([], $this->lire(['status' => 'cancelled'] + $this->journees('e1', '2026-09-10', '2026-09-13')));
    }

    public function test_les_pages_suivantes_sont_lues(): void
    {
        Http::fake(fn (Request $request) => Http::response(str_contains($request->url(), 'pageToken=suite')
            ? ['items' => [$this->journees('e2', '2026-09-20', '2026-09-23')]]
            : ['items' => [$this->journees('e1', '2026-09-10', '2026-09-13')], 'nextPageToken' => 'suite']));

        $this->assertCount(2, $this->google()->occupations([1], CarbonImmutable::parse('2026-09-01'))[1]);
    }

    public function test_seul_un_evenement_de_cette_installation_garde_son_numero_de_reservation(): void
    {
        $repere = fn (string $site): array => ['extendedProperties' => ['private' => ['manoir_reservation_id' => '12', 'manoir_site' => $site]]];
        Http::fake([self::API => Http::response(['items' => [
            $this->journees('ici', '2026-09-10', '2026-09-13') + $repere(config('app.url')),
            $this->journees('ailleurs', '2026-09-20', '2026-09-23') + $repere('https://autre.example'),
        ]])]);

        $lues = $this->google()->occupations([1], CarbonImmutable::parse('2026-09-01'))[1];

        $this->assertSame([12, null], array_column($lues, 'reservation_id'));
    }

    public function test_un_agenda_non_partage_se_distingue_d_une_panne(): void
    {
        Http::fake([
            '*appart1*' => Http::response([], 404),
            '*appart2*' => Http::response([], 503),
        ]);

        $lues = $this->google()->occupations([1, 2], CarbonImmutable::parse('2026-09-01'));

        $this->assertInstanceOf(CalendarMustBeShared::class, $lues[1]);
        $this->assertInstanceOf(RuntimeException::class, $lues[2]);
        $this->assertStringContainsString('503', $lues[2]->getMessage());
    }

    public function test_un_jeton_revoque_est_oublie(): void
    {
        Http::fake([self::API => Http::response([], 401)]);

        $this->google()->occupations([1], CarbonImmutable::parse('2026-09-01'));

        $this->assertNull(Cache::get('google-calendar:access-token'));
    }

    public function test_le_jeton_d_acces_est_demande_une_seule_fois(): void
    {
        Cache::flush();
        Http::fake([
            'oauth2.googleapis.com/token' => Http::response(['access_token' => 'jeton-neuf', 'expires_in' => 3600]),
            self::API => Http::response(['items' => []]),
        ]);

        $this->google()->occupations([1], CarbonImmutable::parse('2026-09-01'));
        $this->google()->occupations([1], CarbonImmutable::parse('2026-09-01'));

        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer jeton-neuf'));
    }

    public function test_sans_cle_de_compte_de_service_rien_n_est_envoye(): void
    {
        Cache::flush();
        config(['calendar_sync.write.credentials' => $this->dossier.'/absente.json']);
        Http::fake();

        $this->assertNull($this->google()->publish($this->reservation()));
        $this->assertInstanceOf(RuntimeException::class, $this->google()->occupations([1], CarbonImmutable::parse('2026-09-01'))[1]);
        Http::assertNothingSent();
    }

    private function ical(string ...$lignes): string
    {
        return implode("\r\n", ['BEGIN:VCALENDAR', ...$lignes, 'END:VCALENDAR', '']);
    }

    private function lireLaCopie(string $ics): array
    {
        Http::fake([self::ICAL => Http::response($ics)]);

        return $this->google()->copiedOccupations([7])[7];
    }

    /**
     * Plusieurs personnes ecrivent dans ces agendas, chacune a sa maniere.
     *
     * @return array<string, array{0: string}>
     */
    public static function titresFantaisistes(): array
    {
        return [
            'format habituel' => ['Réservation du 7 du 10 au 13 août pour Mr Olawole'],
            'sans accent' => ['Reservation du 7 du 10 au 13 aout'],
            'tout en majuscules' => ['RESERVATION APPART 7 DU 10 AU 13'],
            'numero absent' => ['Reservation pour madame Chinasa'],
            'mauvais numero dans le titre' => ['Réservation du 2 du 10 au 13 août'],
            'abreviation' => ['resa 7'],
            'titre vide' => [''],
            'un seul mot' => ['Occupe'],
            'avec emoji' => ['🔒 Bloqué — travaux salle de bain'],
            'ponctuation exotique' => ['Résa n°7 ; du 10/08 au 13/08 : 120.000 FCFA (payé)'],
            'texte tres long' => ['Réservation du 7 du 10 au 13 août pour Monsieur Olawole Adebayo, arrivée tardive vers 23h, prévoir un lit supplémentaire et une bouteille de champagne, paiement par virement déjà reçu, contact au +229 97 00 00 00'],
            'langue etrangere' => ['Booking apartment seven, three nights'],
        ];
    }

    #[DataProvider('titresFantaisistes')]
    public function test_la_copie_est_lue_quel_que_soit_le_titre(string $titre): void
    {
        $lues = $this->lireLaCopie($this->ical('BEGIN:VEVENT', 'UID:e1', 'DTSTART;VALUE=DATE:20990810', 'DTEND;VALUE=DATE:20990813', "SUMMARY:{$titre}", 'END:VEVENT'));

        $this->assertSame(['e1 2099-08-10 2099-08-12'], $this->resumer($lues));
    }

    public function test_la_copie_lit_les_heures_les_fins_absentes_et_les_annulations(): void
    {
        $lues = $this->lireLaCopie($this->ical(
            'BEGIN:VEVENT', 'UID:heures', 'DTSTART:20990810T140000Z', 'DTEND:20990813T110000Z', 'END:VEVENT',
            'BEGIN:VEVENT', 'UID:sansfin', 'DTSTART;VALUE=DATE:20990820', 'SUMMARY:Bloque', 'END:VEVENT',
            'BEGIN:VEVENT', 'UID:annule', 'DTSTART;VALUE=DATE:20990825', 'DTEND;VALUE=DATE:20990828', 'STATUS:CANCELLED', 'END:VEVENT',
        ));

        $this->assertSame(['heures 2099-08-10 2099-08-13', 'sansfin 2099-08-20 2099-08-21'], $this->resumer($lues));
    }

    public function test_un_titre_coupe_sur_deux_lignes_est_recompose(): void
    {
        $lues = $this->lireLaCopie($this->ical('BEGIN:VEVENT', 'UID:e1', 'DTSTART;VALUE=DATE:20990810', 'DTEND;VALUE=DATE:20990813', 'SUMMARY:Reservation pour', '  Mr Olawole', 'END:VEVENT'));

        $this->assertSame('Reservation pour Mr Olawole', $lues[0]['summary']);
    }

    public function test_une_copie_vide_ou_en_panne_ne_se_confondent_pas(): void
    {
        $this->assertSame([], $this->lireLaCopie($this->ical()));
    }

    public function test_une_copie_en_panne_est_une_erreur(): void
    {
        Http::fake([self::ICAL => Http::response('', 500)]);

        $this->assertInstanceOf(RuntimeException::class, $this->google()->copiedOccupations([7])[7]);
    }

    public function test_l_evenement_publie_marque_le_jour_du_depart(): void
    {
        Http::fake([self::API => Http::response(['id' => 'evt123', 'iCalUID' => 'evt123@google.com'])]);

        $this->assertSame(['event_id' => 'evt123', 'uid' => 'evt123@google.com'], $this->google()->publish($this->reservation()));

        Http::assertSent(fn (Request $request) => $request->method() === 'POST'
            && $request['start']['date'] === '2026-09-10'
            // `end.date` est exclusif : le 14 affiche le depart du 13 occupe.
            && $request['end']['date'] === '2026-09-14'
            // Ancien parcours : acompte de 27 000 sur 90 000.
            && $request['summary'] === 'Réservation de l\'appartement 1 du 10/09/2026 au 13/09/2026 (3 nuitées) pour Awa Doe : 27 000 FCFA payé / 30%'
            && $request['colorId'] === '4'
            && $request['extendedProperties']['private'] === ['manoir_reservation_id' => '42', 'manoir_site' => config('app.url')]
            && str_contains($request['description'], '+229 01 02 03 04'));
    }

    public function test_le_titre_d_un_sejour_entierement_paye(): void
    {
        Http::fake([self::API => Http::response(['id' => 'evt123'])]);

        $this->google()->publish($this->reservation(['status' => 'SEJOUR_PAYE', 'check_in' => '2026-09-30', 'check_out' => '2026-10-01', 'stay_amount' => 90000]));

        Http::assertSent(fn (Request $request) => $request['summary'] === 'Réservation de l\'appartement 1 du 30/09/2026 au 01/10/2026 (1 nuitée) pour Awa Doe : 90 000 FCFA payé / 100%');
    }

    public function test_un_evenement_deja_publie_est_modifie_et_non_duplique(): void
    {
        Http::fake([self::API => Http::response(['id' => 'evt123'])]);

        $this->google()->publish($this->reservation(['google_event_id' => 'evt123']));

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request) => $request->method() === 'PUT' && str_contains($request->url(), '/events/evt123'));
    }

    public function test_un_evenement_supprime_a_la_main_est_recree(): void
    {
        Http::fake([self::API => fn (Request $request) => $request->method() === 'PUT'
            ? Http::response(['error' => ['message' => 'Not Found']], 404)
            : Http::response(['id' => 'evt456'])]);

        $this->assertSame('evt456', $this->google()->publish($this->reservation(['google_event_id' => 'evt123']))['event_id']);
    }

    public function test_une_panne_ne_recree_rien(): void
    {
        Http::fake([self::API => Http::response(['error' => ['message' => 'panne']], 500)]);

        $this->assertNull($this->google()->publish($this->reservation(['google_event_id' => 'evt123'])));
        Http::assertNotSent(fn (Request $request) => $request->method() === 'POST');
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public static function reponsesASuppression(): array
    {
        return ['retire' => [204, true], 'deja supprime a la main' => [410, true], 'panne' => [500, false]];
    }

    #[DataProvider('reponsesASuppression')]
    public function test_le_retrait_d_un_evenement(int $code, bool $retire): void
    {
        Http::fake([self::API => Http::response('', $code)]);

        $this->assertSame($retire, $this->google()->remove(1, 'evt123'));
        Http::assertSent(fn (Request $request) => $request->method() === 'DELETE' && str_contains($request->url(), 'appart1') && str_contains($request->url(), '/events/evt123'));
    }

    public function test_un_agenda_cree_est_retrouve_par_son_repere(): void
    {
        config(['calendar_sync.write.calendars' => [1 => 'existant']]);
        $description = null;
        Http::fake([self::API => function (Request $request) use (&$description) {
            if ($request->method() === 'POST') {
                $description = $request['description'];

                return Http::response(['id' => 'neuf']);
            }

            return Http::response(['items' => [['id' => 'neuf', 'description' => $description], ['id' => 'sans-rapport']]]);
        }]);

        $this->assertSame('neuf', $this->google()->createCalendar(3));
        $this->assertSame([1 => 'existant', 3 => 'neuf'], $this->google()->calendars());
    }

    public function test_un_refus_de_google_est_explique(): void
    {
        Http::fake([self::API => Http::response(['error' => ['message' => 'Calendar usage limits exceeded.']], 403)]);

        $this->expectExceptionMessage('Calendar usage limits exceeded.');

        $this->google()->createCalendar(1);
    }

    public function test_un_agenda_n_est_partage_qu_une_fois(): void
    {
        $droits = [];
        Http::fake([self::API => function (Request $request) use (&$droits) {
            if ($request->method() === 'POST') {
                $droits[] = $request->data();
            }

            return Http::response(['items' => $droits]);
        }]);

        $this->assertTrue($this->google()->shareCalendar('agenda1', 'equipe@example.com'));
        $this->assertFalse($this->google()->shareCalendar('agenda1', 'equipe@example.com'));
        $this->assertSame([['role' => 'owner', 'scope' => ['type' => 'user', 'value' => 'equipe@example.com']]], $droits);
    }

    public function test_les_agendas_crees_sont_ranges_dans_l_ordre(): void
    {
        $this->google()->rememberCalendars([2 => 'b', 1 => 'a']);

        $this->assertSame([1 => 'a', 2 => 'b'], json_decode((string) file_get_contents($this->dossier.'/agendas.json'), true));
    }
}
