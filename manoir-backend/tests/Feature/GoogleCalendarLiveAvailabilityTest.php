<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\RoomCategory;
use App\Models\StayExtension;
use App\Models\User;
use App\Services\CalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Disponibilite lue en direct dans l'API Google Agenda.
 *
 * Aucun appel reel : les reponses de Google sont simulees.
 */
class GoogleCalendarLiveAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    /** @var array<int, array<int, array<string, mixed>>> evenements de chaque agenda */
    private array $evenements = [1 => [], 2 => []];

    /** @var array<int, int> code HTTP de chaque agenda */
    private array $codes = [1 => 200, 2 => 200];

    private bool $horsLigne = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-09-01 10:00:00');

        $cle = storage_path('framework/testing/faux-compte-direct.json');
        @mkdir(dirname($cle), 0777, true);
        file_put_contents($cle, json_encode(['client_email' => 'test@exemple.iam.gserviceaccount.com', 'private_key' => 'cle de test']));

        config([
            'calendar_sync.write.credentials' => $cle,
            'calendar_sync.write.calendars' => [1 => 'appart1@group.calendar.google.com', 2 => 'appart2@group.calendar.google.com'],
        ]);

        Cache::flush();
        Cache::put('google-calendar:access-token', 'jeton-de-test', 3600);
        // Synchronisation de fond deja faite : seule la lecture directe joue.
        Cache::put('calendar-sync:last-full', now()->toIso8601String(), now()->addDay());
        Mail::fake();
        Http::preventStrayRequests();
        Http::fake(['www.googleapis.com/*' => function (HttpRequest $request) {
            throw_if($this->horsLigne, new ConnectionException('hors ligne'));

            preg_match('/appart(\d)/', $request->url(), $trouve);
            $numero = (int) $trouve[1];

            return Http::response(['items' => $this->evenements[$numero]], $this->codes[$numero]);
        }]);

        $this->room = Room::where('apartment_number', 1)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function journees(string $id, string $debut, string $fin): array
    {
        return ['id' => $id, 'iCalUID' => "{$id}@google.com", 'status' => 'confirmed', 'summary' => 'Resa telephone',
            'start' => ['date' => $debut], 'end' => ['date' => $fin]];
    }

    private function estLibre(string $arrivee, string $depart): bool
    {
        return $this->postJson("/api/room-categories/{$this->room->type}/check-availability", [
            'room_id' => $this->room->id,
            'check_in' => $arrivee,
            'check_out' => $depart,
        ])
            ->assertOk()
            ->json('available');
    }

    private function demander(string $arrivee = '2026-09-10', string $depart = '2026-09-12'): TestResponse
    {
        return $this->actingAsJwt(User::factory()->create(['phone' => '+2290197000000']))
            ->withIdempotencyKey()
            ->postJson('/api/reservations', [
                'category_type' => RoomCategory::where('type', $this->room->type)->firstOrFail()->type,
                'room_id' => $this->room->id,
                'check_in' => $arrivee,
                'check_out' => $depart,
                'guests' => 1,
            ]);
    }

    public function test_une_reservation_notee_dans_l_agenda_rend_l_appartement_indisponible_des_la_premiere_question(): void
    {
        // Agenda : « du 10 au 12, 2 nuitees », fin exclusive au 13.
        $this->evenements[1] = [$this->journees('e1', '2026-09-10', '2026-09-13')];

        $this->assertFalse($this->estLibre('2026-09-11', '2026-09-14'));
        $this->assertTrue($this->estLibre('2026-09-12', '2026-09-14'), 'Le jour du depart est libre pour une arrivee.');
    }

    public function test_un_evenement_supprime_de_l_agenda_libere_l_appartement(): void
    {
        $this->evenements[1] = [$this->journees('e1', '2026-09-10', '2026-09-13')];
        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));

        $this->evenements[1] = [];
        Cache::forget('calendar-live:last:1');

        $this->assertTrue($this->estLibre('2026-09-10', '2026-09-12'));
    }

    public function test_une_demande_relit_toujours_l_agenda(): void
    {
        // Lecture recente : l'appartement etait libre.
        $this->assertTrue($this->estLibre('2026-09-10', '2026-09-12'));

        // L'equipe vient de noter une reservation par telephone.
        $this->evenements[1] = [$this->journees('e1', '2026-09-10', '2026-09-13')];

        $this->demander()->assertUnprocessable();
        $this->assertSame(0, Reservation::count());
    }

    public function test_un_paiement_est_refuse_si_l_agenda_vient_d_etre_occupe(): void
    {
        $this->demander()->assertCreated();
        $reservation = Reservation::sole();
        $reservation->forceFill(['status' => 'VALIDEE_PAIEMENT_REQUIS', 'payment_deadline' => now()->addHours(12)])->save();
        $this->evenements[1] = [$this->journees('e1', '2026-09-10', '2026-09-13')];

        $this->actingAsJwt($reservation->user)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$reservation->id}/payments")
            ->assertUnprocessable();

        $this->assertSame(0, $reservation->payments()->count());
    }

    public function test_une_prolongation_relit_l_agenda_a_la_demande_a_la_validation_et_au_paiement(): void
    {
        $client = User::factory()->create();
        $reservation = Reservation::create([
            'user_id' => $client->id, 'room_id' => $this->room->id, 'category_type' => $this->room->type,
            'check_in' => '2026-08-30', 'check_out' => '2026-09-03', 'guests' => 1,
            'total_price' => 120000, 'stay_amount' => 120000, 'status' => 'SEJOUR_PAYE',
        ]);
        // Le propre sejour du client, publie par le site, ne le bloque pas.
        $reservation->forceFill(['google_event_id' => 'e0', 'google_ical_uid' => 'e0@google.com', 'google_synced_at' => now()])->save();
        $sejour = $this->journees('e0', '2026-08-30', '2026-09-04');
        $telephone = $this->journees('e1', '2026-09-04', '2026-09-07');

        $demander = fn () => $this->actingAsJwt($client)->withIdempotencyKey()
            ->postJson("/api/reservations/{$reservation->id}/extensions", ['new_check_out' => '2026-09-05']);
        $valider = fn () => $this->actingAsJwt(User::factory()->admin()->create())
            ->postJson('/api/admin/extensions/'.StayExtension::sole()->id.'/approve');

        $this->evenements[1] = [$sejour, $telephone];
        $demander()->assertUnprocessable();
        $this->evenements[1] = [$sejour];
        $demander()->assertCreated();

        $this->evenements[1] = [$sejour, $telephone];
        $this->actingAsJwt($client)
            ->putJson('/api/extensions/'.StayExtension::sole()->id, ['new_check_out' => '2026-09-06'])
            ->assertUnprocessable();
        $valider()->assertUnprocessable();
        $this->evenements[1] = [$sejour];
        $valider()->assertOk();

        $this->evenements[1] = [$sejour, $telephone];
        $this->actingAsJwt($client)->withIdempotencyKey()
            ->postJson('/api/extensions/'.StayExtension::sole()->id.'/payments')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'L\'appartement n\'est plus disponible sur ces nuits. Aucun paiement n\'a été engagé.');
        $this->assertSame(0, $reservation->payments()->count());
    }

    public function test_google_en_panne_garde_les_dernieres_occupations_connues(): void
    {
        $this->evenements[1] = [$this->journees('e1', '2026-09-10', '2026-09-13')];
        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));

        $this->horsLigne = true;
        Cache::forget('calendar-live:last:1');

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));
        $this->demander('2026-09-20', '2026-09-22')->assertCreated();
    }

    public function test_l_agenda_d_un_appartement_en_erreur_ne_bloque_pas_les_autres(): void
    {
        $this->codes[2] = 500;
        $this->evenements[1] = [$this->journees('e1', '2026-09-10', '2026-09-13')];

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));
    }

    public function test_les_consultations_rapprochees_partagent_la_meme_lecture(): void
    {
        $this->getJson("/api/rooms/{$this->room->slug}")->assertOk();
        $this->getJson("/api/rooms/{$this->room->slug}")->assertOk();

        Http::assertSentCount(2); // un appel par agenda, une seule fois
    }

    /** Occupation montree sur la carte de l'appartement 1. */
    private function occupationAffichee(): string
    {
        return collect($this->getJson('/api/room-categories')->assertOk()->json())
            ->pluck('units')->collapse()->firstWhere('id', $this->room->id)['availability']['status'];
    }

    private function agendasLusIlYA(int $secondes): void
    {
        foreach ([1, 2] as $numero) {
            Cache::put("calendar-live:last:{$numero}", microtime(true) - $secondes, now()->addDays(7));
        }
    }

    public function test_le_catalogue_s_affiche_sans_attendre_l_agenda_puis_se_met_a_jour(): void
    {
        $this->agendasLusIlYA(300);
        $this->evenements[1] = [$this->journees('e1', '2026-09-01', '2026-09-04')];

        $this->assertSame('free', $this->occupationAffichee(), 'La derniere lecture connue est montree.');
        Http::assertSentCount(2);
        $this->assertSame('occupied', $this->occupationAffichee(), 'L\'agenda a ete relu apres la reponse.');
        Http::assertSentCount(2);
    }

    public function test_des_dates_restent_verifiees_dans_l_agenda_malgre_un_catalogue_en_retard(): void
    {
        $this->agendasLusIlYA(300);
        $this->evenements[1] = [$this->journees('e1', '2026-09-10', '2026-09-13')];

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));
        $this->demander()->assertUnprocessable();
    }

    public function test_sans_lecture_recente_le_catalogue_attend_l_agenda(): void
    {
        $this->evenements[1] = [$this->journees('e1', '2026-09-01', '2026-09-04')];
        $this->assertSame('occupied', $this->occupationAffichee(), 'Premiere lecture.');

        $this->evenements[1] = [];
        $this->agendasLusIlYA(2 * 86400);
        $this->assertSame('free', $this->occupationAffichee(), 'Lecture trop ancienne.');
    }

    public function test_la_taille_de_la_reponse_est_annoncee(): void
    {
        $response = $this->getJson('/api/room-categories')->assertOk();

        $response->assertHeader('Content-Length', (string) strlen($response->getContent()));
    }

    public function test_un_evenement_avec_des_heures_garde_la_derniere_nuit(): void
    {
        // Arrivee le 10 a 14 h, depart le 13 a 11 h : trois nuits.
        $this->evenements[1] = [[
            'id' => 'h1', 'iCalUID' => 'h1@google.com', 'summary' => 'Arrivee 14h',
            'start' => ['dateTime' => '2026-09-10T14:00:00+01:00'], 'end' => ['dateTime' => '2026-09-13T11:00:00+01:00'],
        ]];

        $this->assertFalse($this->estLibre('2026-09-12', '2026-09-13'));
        $this->assertTrue($this->estLibre('2026-09-13', '2026-09-14'));
    }

    public function test_chaque_occurrence_d_un_evenement_repete_bloque(): void
    {
        $this->evenements[1] = [
            ['id' => 'r_1', 'recurringEventId' => 'r'] + $this->journees('r', '2026-09-10', '2026-09-12'),
            ['id' => 'r_2', 'recurringEventId' => 'r'] + $this->journees('r', '2026-09-17', '2026-09-19'),
        ];

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-11'));
        $this->assertFalse($this->estLibre('2026-09-17', '2026-09-18'));
    }

    public function test_un_evenement_partage_entre_deux_agendas_bloque_les_deux_appartements(): void
    {
        $this->evenements = array_fill_keys([1, 2], [$this->journees('batiment', '2026-09-10', '2026-09-13')]);

        app(CalendarSyncService::class)->actualiser();
        app(CalendarSyncService::class)->actualiser();

        $this->assertEqualsCanonicalizing([1, 2], RoomBlock::with('room')->get()->pluck('room.apartment_number')->all());
    }

    public function test_les_pages_suivantes_de_google_sont_lues(): void
    {
        Http::swap(new Factory);
        config(['calendar_sync.write.calendars' => [1 => 'appart1@group.calendar.google.com']]);
        Http::fake(fn (HttpRequest $request) => Http::response(str_contains($request->url(), 'pageToken=suite')
            ? ['items' => [$this->journees('e2', '2026-09-20', '2026-09-23')]]
            : ['items' => [$this->journees('e1', '2026-09-10', '2026-09-13')], 'nextPageToken' => 'suite']));

        app(CalendarSyncService::class)->actualiser();

        $this->assertSame(2, RoomBlock::count());
    }

    public function test_le_sejour_publie_par_le_site_n_est_pas_un_blocage_exterieur(): void
    {
        $this->demander()->assertCreated();
        Reservation::sole()->forceFill(['status' => 'SEJOUR_PAYE', 'google_event_id' => 'e1', 'google_ical_uid' => 'e1@google.com'])->save();
        $this->evenements[1] = [$this->journees('e1', '2026-09-10', '2026-09-13')];

        app(CalendarSyncService::class)->actualiser();

        $this->assertSame(0, RoomBlock::count());
    }

    /**
     * @return array<string, mixed>
     */
    private function ecritParLeSite(string $id, int $reservation, string $site): array
    {
        return $this->journees($id, '2026-09-10', '2026-09-13')
            + ['extendedProperties' => ['private' => ['manoir_reservation_id' => (string) $reservation, 'manoir_site' => $site]]];
    }

    public function test_une_reservation_supprimee_de_la_base_libere_l_appartement_et_l_agenda(): void
    {
        $this->evenements[1] = [
            $this->ecritParLeSite('supprimee', 9999, config('app.url')),
            $this->journees('telephone', '2026-09-25', '2026-09-28'),
        ];
        $this->demander('2026-09-20', '2026-09-22')->assertCreated();

        $this->assertTrue($this->estLibre('2026-09-10', '2026-09-12'));
        $this->assertFalse($this->estLibre('2026-09-25', '2026-09-27'));

        app(CalendarSyncService::class)->synchroniser();

        $supprimes = Http::recorded(fn (HttpRequest $request) => $request->method() === 'DELETE')->map(fn ($echange) => $echange[0]->url());
        $this->assertCount(1, $supprimes);
        $this->assertStringEndsWith('/events/supprimee', $supprimes->first());
    }

    public function test_l_evenement_d_une_autre_installation_reste_une_occupation(): void
    {
        $this->evenements[1] = [$this->ecritParLeSite('production', 9999, 'https://lemanoir.bj')];
        $this->demander('2026-09-20', '2026-09-22')->assertCreated();

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));
        app(CalendarSyncService::class)->synchroniser();

        Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'DELETE');
    }

    public function test_une_base_videe_par_accident_ne_vide_pas_l_agenda(): void
    {
        $this->evenements[1] = [$this->ecritParLeSite('sejour', 12, config('app.url'))];

        app(CalendarSyncService::class)->synchroniser();

        Http::assertNotSent(fn (HttpRequest $request) => $request->method() === 'DELETE');
    }

    public function test_l_adresse_ical_ne_remplace_que_un_agenda_non_partage(): void
    {
        config(['calendar_sync.apartments' => [1 => 'https://ical.test/1.ics', 2 => 'https://ical.test/2.ics']]);
        Http::fake(['ical.test/*' => Http::response("BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\nUID:ical\r\nDTSTART;VALUE=DATE:20260910\r\nDTEND;VALUE=DATE:20260913\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n")]);
        $this->codes = [1 => 404, 2 => 503];

        $rapport = app(CalendarSyncService::class)->synchroniser();

        $this->assertSame('iCal', $rapport['appartements'][1]['source']);
        $this->assertSame([2], array_keys($rapport['erreurs']));
        Http::assertNotSent(fn (HttpRequest $request) => $request->url() === 'https://ical.test/2.ics');
    }
}
