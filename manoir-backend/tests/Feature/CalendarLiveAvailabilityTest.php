<?php

namespace Tests\Feature;

use App\Contracts\Services\CalendarProvider;
use App\Exceptions\CalendarMustBeShared;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\RoomCategory;
use App\Models\StayExtension;
use App\Models\User;
use App\Services\CalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\Fixtures\FakeCalendarProvider;
use Tests\TestCase;

/** Disponibilite lue en direct dans les agendas de l'equipe. */
class CalendarLiveAvailabilityTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private FakeCalendarProvider $agenda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-09-01 10:00:00');

        Cache::flush();
        // Synchronisation de fond deja faite : seule la lecture directe joue.
        Cache::put('calendar-sync:last-full', now()->toIso8601String(), now()->addDay());
        Mail::fake();
        $this->agenda = new FakeCalendarProvider;
        $this->agenda->live = [1 => [], 2 => []];
        $this->app->instance(CalendarProvider::class, $this->agenda);

        $this->room = Room::where('apartment_number', 1)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function occupation(string $id, string $arrivee, string $depart, ?int $reservation = null): array
    {
        return FakeCalendarProvider::occupation($arrivee, $depart, $id, $reservation);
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
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-10', '2026-09-12')];

        $this->assertFalse($this->estLibre('2026-09-11', '2026-09-14'));
        $this->assertTrue($this->estLibre('2026-09-12', '2026-09-14'), 'Le jour du depart est libre pour une arrivee.');
    }

    public function test_un_evenement_supprime_de_l_agenda_libere_l_appartement(): void
    {
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-10', '2026-09-12')];
        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));

        $this->agenda->live[1] = [];
        Cache::forget('calendar-live:last:1');

        $this->assertTrue($this->estLibre('2026-09-10', '2026-09-12'));
    }

    public function test_une_demande_relit_toujours_l_agenda(): void
    {
        // Lecture recente : l'appartement etait libre.
        $this->assertTrue($this->estLibre('2026-09-10', '2026-09-12'));

        // L'equipe vient de noter une reservation par telephone.
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-10', '2026-09-12')];

        $this->demander()->assertUnprocessable();
        $this->assertSame(0, Reservation::count());
    }

    public function test_un_paiement_est_refuse_si_l_agenda_vient_d_etre_occupe(): void
    {
        $this->demander()->assertCreated();
        $reservation = Reservation::sole();
        $reservation->forceFill(['status' => 'VALIDEE_PAIEMENT_REQUIS', 'payment_deadline' => now()->addHours(12)])->save();
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-10', '2026-09-12')];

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
        $reservation->forceFill(['google_event_id' => 'e0', 'google_ical_uid' => 'e0@agenda.test', 'google_synced_at' => now()])->save();
        $sejour = $this->occupation('e0', '2026-08-30', '2026-09-03');
        $telephone = $this->occupation('e1', '2026-09-04', '2026-09-06');

        $demander = fn () => $this->actingAsJwt($client)->withIdempotencyKey()
            ->postJson("/api/reservations/{$reservation->id}/extensions", ['new_check_out' => '2026-09-05']);
        $valider = fn () => $this->actingAsJwt(User::factory()->admin()->create())
            ->postJson('/api/admin/extensions/'.StayExtension::sole()->id.'/approve');

        $this->agenda->live[1] = [$sejour, $telephone];
        $demander()->assertUnprocessable();
        $this->agenda->live[1] = [$sejour];
        $demander()->assertCreated();

        $this->agenda->live[1] = [$sejour, $telephone];
        $this->actingAsJwt($client)
            ->putJson('/api/extensions/'.StayExtension::sole()->id, ['new_check_out' => '2026-09-06'])
            ->assertUnprocessable();
        $valider()->assertUnprocessable();
        $this->agenda->live[1] = [$sejour];
        $valider()->assertOk();

        $this->agenda->live[1] = [$sejour, $telephone];
        $this->actingAsJwt($client)->withIdempotencyKey()
            ->postJson('/api/extensions/'.StayExtension::sole()->id.'/payments')
            ->assertUnprocessable()
            ->assertJsonPath('message', 'L\'appartement n\'est plus disponible sur ces nuits. Aucun paiement n\'a été engagé.');
        $this->assertSame(0, $reservation->payments()->count());
    }

    public function test_un_agenda_en_panne_garde_les_dernieres_occupations_connues(): void
    {
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-10', '2026-09-12')];
        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));

        $this->agenda->live[1] = new RuntimeException('hors ligne');
        Cache::forget('calendar-live:last:1');

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));
        $this->demander('2026-09-20', '2026-09-22')->assertCreated();
    }

    public function test_l_agenda_d_un_appartement_en_erreur_ne_bloque_pas_les_autres(): void
    {
        $this->agenda->live[2] = new RuntimeException('HTTP 500');
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-10', '2026-09-12')];

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));
    }

    public function test_les_consultations_rapprochees_partagent_la_meme_lecture(): void
    {
        $this->getJson("/api/rooms/{$this->room->slug}")->assertOk();
        $this->getJson("/api/rooms/{$this->room->slug}")->assertOk();

        $this->assertSame([1, 2], $this->agenda->read); // chaque agenda, une seule fois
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
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-01', '2026-09-03')];

        $this->assertSame('free', $this->occupationAffichee(), 'La derniere lecture connue est montree.');
        $this->assertSame([1, 2], $this->agenda->read);
        $this->assertSame('occupied', $this->occupationAffichee(), 'L\'agenda a ete relu apres la reponse.');
        $this->assertSame([1, 2], $this->agenda->read);
    }

    public function test_des_dates_restent_verifiees_dans_l_agenda_malgre_un_catalogue_en_retard(): void
    {
        $this->agendasLusIlYA(300);
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-10', '2026-09-12')];

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));
        $this->demander()->assertUnprocessable();
    }

    public function test_sans_lecture_recente_le_catalogue_attend_l_agenda(): void
    {
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-01', '2026-09-03')];
        $this->assertSame('occupied', $this->occupationAffichee(), 'Premiere lecture.');

        $this->agenda->live[1] = [];
        $this->agendasLusIlYA(2 * 86400);
        $this->assertSame('free', $this->occupationAffichee(), 'Lecture trop ancienne.');
    }

    public function test_la_taille_de_la_reponse_est_annoncee(): void
    {
        $response = $this->getJson('/api/room-categories')->assertOk();

        $response->assertHeader('Content-Length', (string) strlen($response->getContent()));
    }

    public function test_un_evenement_partage_entre_deux_agendas_bloque_les_deux_appartements(): void
    {
        $this->agenda->live = array_fill_keys([1, 2], [$this->occupation('batiment', '2026-09-10', '2026-09-12')]);

        app(CalendarSyncService::class)->actualiser();
        app(CalendarSyncService::class)->actualiser();

        $this->assertEqualsCanonicalizing([1, 2], RoomBlock::with('room')->get()->pluck('room.apartment_number')->all());
    }

    public function test_le_sejour_publie_par_le_site_n_est_pas_un_blocage_exterieur(): void
    {
        $this->demander()->assertCreated();
        Reservation::sole()->forceFill(['status' => 'SEJOUR_PAYE', 'google_event_id' => 'e1', 'google_ical_uid' => 'e1@agenda.test'])->save();
        $this->agenda->live[1] = [$this->occupation('e1', '2026-09-10', '2026-09-12')];

        app(CalendarSyncService::class)->actualiser();

        $this->assertSame(0, RoomBlock::count());
    }

    public function test_une_reservation_supprimee_de_la_base_libere_l_appartement_et_l_agenda(): void
    {
        $this->agenda->live[1] = [
            $this->occupation('supprimee', '2026-09-10', '2026-09-12', reservation: 9999),
            $this->occupation('telephone', '2026-09-25', '2026-09-27'),
        ];
        $this->demander('2026-09-20', '2026-09-22')->assertCreated();

        $this->assertTrue($this->estLibre('2026-09-10', '2026-09-12'));
        $this->assertFalse($this->estLibre('2026-09-25', '2026-09-27'));

        app(CalendarSyncService::class)->synchroniser();

        $this->assertSame(['supprimee'], $this->agenda->removed);
    }

    public function test_l_evenement_d_une_autre_installation_reste_une_occupation(): void
    {
        $this->agenda->live[1] = [$this->occupation('production', '2026-09-10', '2026-09-12')];
        $this->demander('2026-09-20', '2026-09-22')->assertCreated();

        $this->assertFalse($this->estLibre('2026-09-10', '2026-09-12'));
        app(CalendarSyncService::class)->synchroniser();

        $this->assertSame([], $this->agenda->removed);
    }

    public function test_une_base_videe_par_accident_ne_vide_pas_l_agenda(): void
    {
        $this->agenda->live[1] = [$this->occupation('sejour', '2026-09-10', '2026-09-12', reservation: 12)];

        app(CalendarSyncService::class)->synchroniser();

        $this->assertSame([], $this->agenda->removed);
    }

    public function test_la_copie_ne_remplace_que_un_agenda_non_partage(): void
    {
        $this->agenda->live = [1 => new CalendarMustBeShared, 2 => new RuntimeException('HTTP 503')];
        $this->agenda->copied = array_fill_keys([1, 2], [$this->occupation('copie', '2026-09-10', '2026-09-12')]);

        $rapport = app(CalendarSyncService::class)->synchroniser();

        $this->assertSame('iCal', $rapport['appartements'][1]['source']);
        $this->assertSame([2], array_keys($rapport['erreurs']));
        // Lu en direct (1, 2), puis la seule copie utile.
        $this->assertSame([1, 2, 1], $this->agenda->read);
    }
}
