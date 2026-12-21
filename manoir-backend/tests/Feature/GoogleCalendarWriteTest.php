<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\User;
use App\Services\CalendarSyncService;
use App\Services\GoogleCalendarWriter;
use App\Services\IcalParser;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Ecriture des reservations du site dans les agendas Google.
 *
 * Aucun appel reel : les reponses de Google sont simulees. Le compte de service
 * du Manoir n'est jamais sollicite par la suite de tests.
 */
class GoogleCalendarWriteTest extends TestCase
{
    use RefreshDatabase;

    private const AGENDA = 'appartement1@group.calendar.google.com';

    private Room $room;

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        // Les scenarios utilisent des dates fixes de septembre 2026 : on fige
        // l'horloge pour que la suite reste valable apres cette periode.
        $this->travelTo('2026-09-01 10:00:00');

        $this->room = Room::where('apartment_number', 1)->firstOrFail();

        config([
            'calendar_sync.write.enabled' => true,
            'calendar_sync.write.credentials' => $this->cleFactice(),
            'calendar_sync.write.calendars' => [1 => self::AGENDA],
            'calendar_sync.checkout_day_is_marked_occupied' => true,
        ]);

        Cache::put('google-calendar:access-token', 'jeton-de-test', 600);

        $client = User::factory()->create(['name' => 'Awa Doe', 'phone' => '+229 01 02 03 04']);

        $this->reservation = Reservation::create([
            'user_id' => $client->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => '2026-09-10',
            'check_out' => '2026-09-13',
            'guests' => 2,
            'total_price' => 90000,
            'deposit_amount' => 27000,
            'status' => 'CONFIRMEE',
        ]);
    }

    protected function tearDown(): void
    {
        $this->travelBack();

        parent::tearDown();
    }

    /**
     * Cle de compte de service jetable : la vraie ne doit jamais servir en test.
     */
    private function cleFactice(): string
    {
        $chemin = storage_path('framework/testing/faux-compte-service.json');

        if (! is_dir(dirname($chemin))) {
            mkdir(dirname($chemin), 0777, true);
        }

        file_put_contents($chemin, json_encode([
            'client_email' => 'test@exemple.iam.gserviceaccount.com',
            'private_key' => '-- cle de test --',
        ]));

        return $chemin;
    }

    public function test_l_evenement_couvre_la_nuit_du_depart_comme_dans_l_agenda(): void
    {
        Http::fake([
            'www.googleapis.com/*' => Http::response(['id' => 'evt123', 'iCalUID' => 'evt123@google.com']),
        ]);

        $this->assertTrue(app(GoogleCalendarWriter::class)->publier($this->reservation));

        Http::assertSent(function ($requete) {
            $corps = $requete->data();

            // Arrivee le 10, depart le 13. `end.date` etant exclusif chez
            // Google, il faut le 14 pour que l'agenda affiche le 13 occupe :
            // c'est la convention suivie a la main par l'equipe, et celle que
            // l'import retranche ensuite.
            return $corps['start']['date'] === '2026-09-10'
                && $corps['end']['date'] === '2026-09-14'
                // Ancien parcours : acompte de 27 000 sur 90 000.
                && $corps['summary'] === 'Réservation de l\'appartement 1 du 10/09/2026 au 13/09/2026 (3 nuitées) pour Awa Doe : 27 000 FCFA payé / 30%'
                && $corps['colorId'] === '4'
                && $corps['extendedProperties']['private'] === ['manoir_reservation_id' => (string) $this->reservation->id, 'manoir_site' => config('app.url')]
                && str_contains($corps['description'], '+229 01 02 03 04');
        });

        $this->reservation->refresh();
        $this->assertSame('evt123', $this->reservation->google_event_id);
        $this->assertSame('evt123@google.com', $this->reservation->google_ical_uid);
    }

    public function test_le_titre_d_un_sejour_entierement_paye(): void
    {
        $this->reservation->update(['status' => 'SEJOUR_PAYE', 'check_in' => '2026-09-30', 'check_out' => '2026-10-01', 'stay_amount' => 90000]);
        Http::fake(['www.googleapis.com/*' => Http::response(['id' => 'evt123', 'iCalUID' => 'evt123@google.com'])]);

        app(GoogleCalendarWriter::class)->publier($this->reservation);

        Http::assertSent(fn ($requete) => $requete->data()['summary'] === 'Réservation de l\'appartement 1 du 30/09/2026 au 01/10/2026 (1 nuitée) pour Awa Doe : 90 000 FCFA payé / 100%');
    }

    public function test_un_sejour_paye_sans_evenement_est_rattrape(): void
    {
        $this->reservation->forceFill(['status' => 'CONFIRMEE'])->save();

        Http::fake([
            'www.googleapis.com/*' => Http::response(['id' => 'evt999', 'iCalUID' => 'evt999@google.com']),
        ]);

        // L'ecriture immediate peut echouer (reseau lent, delai depasse) :
        // sans rattrapage, la reservation resterait absente de l'agenda et
        // l'equipe pourrait relouer la periode.
        $this->assertSame(1, app(GoogleCalendarWriter::class)->publierEnRetard());

        $this->assertSame('evt999', $this->reservation->fresh()->google_event_id);
    }

    public function test_le_rattrapage_ignore_ce_qui_est_deja_publie(): void
    {
        $this->reservation->forceFill([
            'status' => 'CONFIRMEE',
            'google_event_id' => 'evt123',
            'google_synced_at' => now(),
        ])->save();

        Http::fake();

        $this->assertSame(0, app(GoogleCalendarWriter::class)->publierEnRetard());

        Http::assertNothingSent();
    }

    public function test_une_reservation_deja_publiee_est_modifiee_et_non_dupliquee(): void
    {
        $this->reservation->forceFill(['google_event_id' => 'evt123'])->save();

        Http::fake([
            'www.googleapis.com/*' => Http::response(['id' => 'evt123', 'iCalUID' => 'evt123@google.com']),
        ]);

        app(GoogleCalendarWriter::class)->publier($this->reservation);

        Http::assertSent(fn ($requete) => $requete->method() === 'PUT'
            && str_contains($requete->url(), '/events/evt123'));
    }

    public function test_un_evenement_supprime_a_la_main_est_recree(): void
    {
        $this->reservation->forceFill(['google_event_id' => 'evt123'])->save();
        Http::fake(['www.googleapis.com/*' => fn ($requete) => $requete->method() === 'PUT'
            ? Http::response(['error' => ['message' => 'Not Found']], 404)
            : Http::response(['id' => 'evt456', 'iCalUID' => 'evt456@google.com'])]);

        $this->assertTrue(app(GoogleCalendarWriter::class)->publier($this->reservation));
        $this->assertSame('evt456', $this->reservation->fresh()->google_event_id);
    }

    public function test_une_prolongation_payee_pendant_une_panne_est_reportee_sans_doublon(): void
    {
        // Prolongation payee : le depart a change, l'evenement pas encore.
        $this->reservation->forceFill(['check_out' => '2026-09-15', 'google_event_id' => 'evt123', 'google_synced_at' => null])->save();
        $enPanne = true;
        Http::fake(['www.googleapis.com/*' => function () use (&$enPanne) {
            return $enPanne
                ? Http::response(['error' => ['message' => 'panne']], 500)
                : Http::response(['id' => 'evt123', 'iCalUID' => 'evt123@google.com']);
        }]);

        $this->assertFalse(app(GoogleCalendarWriter::class)->publier($this->reservation));
        $this->assertSame('evt123', $this->reservation->fresh()->google_event_id);

        $enPanne = false;
        $this->assertSame(1, app(GoogleCalendarWriter::class)->publierEnRetard());
        $this->assertSame(0, app(GoogleCalendarWriter::class)->publierEnRetard());

        Http::assertNotSent(fn ($requete) => $requete->method() === 'POST');
        // Fin exclusive chez Google : le 16 affiche le depart du 15.
        Http::assertSent(fn ($requete) => $requete->method() === 'PUT' && $requete->data()['end']['date'] === '2026-09-16');
    }

    public function test_l_annulation_retire_l_evenement_de_l_agenda(): void
    {
        $this->reservation->forceFill(['google_event_id' => 'evt123'])->save();

        Http::fake(['www.googleapis.com/*' => Http::response('', 204)]);

        $this->assertTrue(app(GoogleCalendarWriter::class)->retirer($this->reservation));

        Http::assertSent(fn ($requete) => $requete->method() === 'DELETE');

        $this->reservation->refresh();
        $this->assertNull($this->reservation->google_event_id);
    }

    public function test_une_suppression_refusee_garde_la_reference_pour_retenter(): void
    {
        $this->reservation->forceFill(['google_event_id' => 'evt123', 'google_ical_uid' => 'uid123'])->save();
        Http::fake(['www.googleapis.com/*' => Http::response(['error' => ['message' => 'panne']], 500)]);

        $this->assertFalse(app(GoogleCalendarWriter::class)->retirer($this->reservation));

        // Sans cette reference, l'evenement serait reimporte comme une
        // occupation exterieure et l'appartement resterait bloque.
        $this->reservation->refresh();
        $this->assertSame('evt123', $this->reservation->google_event_id);
        $this->assertSame('uid123', $this->reservation->google_ical_uid);
    }

    public function test_un_evenement_deja_supprime_a_la_main_est_oublie(): void
    {
        $this->reservation->forceFill(['google_event_id' => 'evt123'])->save();
        Http::fake(['www.googleapis.com/*' => Http::response(['error' => ['message' => 'Resource has been deleted']], 410)]);

        $this->assertTrue(app(GoogleCalendarWriter::class)->retirer($this->reservation));
        $this->assertNull($this->reservation->fresh()->google_event_id);
    }

    public function test_le_rattrapage_retire_les_evenements_des_reservations_annulees(): void
    {
        $this->reservation->forceFill(['status' => 'ANNULEE', 'google_event_id' => 'evt123'])->save();
        $encoreValable = Reservation::create([
            'user_id' => $this->reservation->user_id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => '2026-09-20',
            'check_out' => '2026-09-22',
            'guests' => 1,
            'total_price' => 60000,
            'status' => 'SEJOUR_PAYE',
        ]);
        $encoreValable->forceFill(['google_event_id' => 'evt456'])->save();
        Http::fake(['www.googleapis.com/*' => Http::response('', 204)]);

        $this->assertSame(1, app(GoogleCalendarWriter::class)->retirerEnRetard());

        Http::assertSent(fn ($requete) => $requete->method() === 'DELETE' && str_contains($requete->url(), '/events/evt123'));
        Http::assertNotSent(fn ($requete) => str_contains($requete->url(), '/events/evt456'));
        $this->assertNull($this->reservation->fresh()->google_event_id);
        $this->assertSame('evt456', $encoreValable->fresh()->google_event_id);
    }

    public function test_une_panne_de_google_ne_fait_pas_echouer_la_reservation(): void
    {
        Http::fake(['www.googleapis.com/*' => Http::response(['error' => ['message' => 'panne']], 500)]);

        $this->assertFalse(app(GoogleCalendarWriter::class)->publier($this->reservation));

        // La reservation reste confirmee : le client a paye, cela prime.
        $this->assertSame('CONFIRMEE', $this->reservation->fresh()->status);
    }

    /**
     * Nombre d'appels a Google deja partis quand la reponse est prete.
     */
    private function compterLesAppelsAvantReponse(?int &$avant): void
    {
        Event::listen(RequestHandled::class, function () use (&$avant): void {
            $avant = Http::recorded(fn ($requete) => str_contains($requete->url(), 'googleapis.com'))->count();
        });
    }

    public function test_l_annulation_repond_avant_de_retirer_l_evenement(): void
    {
        Mail::fake();
        $this->reservation->forceFill(['google_event_id' => 'evt123'])->save();
        Http::fake(['www.googleapis.com/*' => Http::response('', 204)]);
        $this->compterLesAppelsAvantReponse($avant);

        $reponse = $this->actingAsJwt($this->reservation->user)
            ->postJson("/api/reservations/{$this->reservation->id}/cancel", ['reason' => 'Voyage reporté'])
            ->assertOk();

        // Sans cet en-tete, `php artisan serve` ferait attendre le client quand meme.
        $reponse->assertHeader('Content-Length', (string) strlen($reponse->getContent()));
        $this->assertSame(0, $avant);
        Http::assertSent(fn ($requete) => $requete->method() === 'DELETE' && str_contains($requete->url(), '/events/evt123'));
        $this->assertNull($this->reservation->fresh()->google_event_id);
    }

    public function test_le_paiement_verifie_repond_avant_de_publier_le_sejour(): void
    {
        Mail::fake();
        config(['feexpay.mode' => 'LIVE', 'feexpay.base_url' => 'https://api-v2.feexpay.me']);
        $this->reservation->update([
            'status' => 'VALIDEE_PAIEMENT_REQUIS',
            'stay_amount' => 90000,
            'approved_at' => now(),
            'payment_deadline' => now()->addHours(12),
        ]);
        $paiement = Payment::create([
            'reservation_id' => $this->reservation->id,
            'payment_method' => 'widget',
            'provider' => 'feexpay',
            'transaction_id' => 'MANOIRAGENDA1',
            'payment_type' => Payment::TYPE_STAY,
            'status' => Payment::STATUS_PENDING,
            'amount' => 90000,
        ]);
        Http::fake([
            'www.googleapis.com/*' => Http::response(['id' => 'evt123', 'iCalUID' => 'evt123@google.com']),
            'api-v2.feexpay.me/*' => Http::response([
                'reference' => 'fp-1',
                'status' => 'SUCCESSFUL',
                'amount' => 90000,
                'callback_info' => ['manoir_payment' => 'MANOIRAGENDA1'],
            ]),
        ]);
        $this->compterLesAppelsAvantReponse($avant);

        $this->actingAsJwt($this->reservation->user)
            ->postJson("/api/payments/{$paiement->id}/verify", ['transaction_id' => 'fp-1'])
            ->assertOk();

        $this->assertSame(0, $avant);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame('evt123', $this->reservation->fresh()->google_event_id);
    }

    public function test_un_sejour_annule_avant_le_report_n_est_pas_publie(): void
    {
        Http::fake(['www.googleapis.com/*' => Http::response(['id' => 'evt123'])]);

        app(GoogleCalendarWriter::class)->reporterApresReponse($this->reservation);
        Reservation::whereKey($this->reservation->id)->update(['status' => 'ANNULEE']);
        defer()->invoke();

        Http::assertNothingSent();
    }

    public function test_sans_cle_de_compte_de_service_rien_n_est_envoye(): void
    {
        config(['calendar_sync.write.credentials' => storage_path('cle-absente.json')]);

        Http::fake();

        $this->assertFalse(app(GoogleCalendarWriter::class)->publier($this->reservation));

        Http::assertNothingSent();
    }

    /**
     * Le piege principal : sans garde-fou, l'evenement que le site vient
     * d'ecrire revient par le flux iCal et bloque l'appartement une seconde
     * fois, pour la meme reservation.
     */
    public function test_l_evenement_ecrit_par_le_site_n_est_pas_reimporte_comme_blocage(): void
    {
        $this->reservation->forceFill([
            'google_event_id' => 'evt123',
            'google_ical_uid' => 'evt123@google.com',
        ])->save();

        $ics = implode("\r\n", [
            'BEGIN:VCALENDAR',
            'BEGIN:VEVENT',
            'UID:evt123@google.com',
            'SUMMARY:Site - Awa Doe - 3 nuitees',
            'DTSTART;VALUE=DATE:20260910',
            'DTEND;VALUE=DATE:20260914',
            'END:VEVENT',
            'BEGIN:VEVENT',
            'UID:autre@google.com',
            'SUMMARY:Reservation telephone',
            'DTSTART;VALUE=DATE:20260920',
            'DTEND;VALUE=DATE:20260923',
            'END:VEVENT',
            'END:VCALENDAR',
        ]);

        config([
            'calendar_sync.apartments' => [1 => 'https://exemple.test/agenda-1.ics'],
            'calendar_sync.write.calendars' => [], // lecture par iCal, pas par l'API
        ]);
        Http::fake(['exemple.test/*' => Http::response($ics)]);

        app(CalendarSyncService::class, ['parser' => new IcalParser])->synchroniser();

        $blocs = RoomBlock::where('room_id', $this->room->id)->get();

        $this->assertCount(1, $blocs, 'Seule la reservation prise au telephone doit produire un blocage.');
        $this->assertSame('autre@google.com', $blocs->first()->external_id);
    }
}
