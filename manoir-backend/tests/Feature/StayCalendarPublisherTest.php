<?php

namespace Tests\Feature;

use App\Contracts\Services\CalendarProvider;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Models\User;
use App\Services\CalendarSyncService;
use App\Services\StayCalendarPublisher;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Tests\Fixtures\FakeCalendarProvider;
use Tests\TestCase;

/** Report des sejours payes dans l'agenda de leur appartement. */
class StayCalendarPublisherTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private Reservation $reservation;

    private FakeCalendarProvider $agenda;

    protected function setUp(): void
    {
        parent::setUp();

        // Les scenarios utilisent des dates fixes de septembre 2026 : on fige
        // l'horloge pour que la suite reste valable apres cette periode.
        $this->travelTo('2026-09-01 10:00:00');

        $this->room = Room::where('apartment_number', 1)->firstOrFail();

        $this->agenda = new FakeCalendarProvider;
        $this->app->instance(CalendarProvider::class, $this->agenda);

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

    public function test_un_sejour_publie_garde_la_reference_de_son_evenement(): void
    {
        $this->assertTrue(app(StayCalendarPublisher::class)->publier($this->reservation));

        $this->reservation->refresh();
        $this->assertSame("evt-{$this->reservation->id}", $this->reservation->google_event_id);
        $this->assertSame("evt-{$this->reservation->id}@agenda.test", $this->reservation->google_ical_uid);
    }

    public function test_un_sejour_paye_sans_evenement_est_rattrape(): void
    {
        $this->reservation->forceFill(['status' => 'CONFIRMEE'])->save();

        // L'ecriture immediate peut echouer (reseau lent, delai depasse) :
        // sans rattrapage, la reservation resterait absente de l'agenda et
        // l'equipe pourrait relouer la periode.
        $this->assertSame(1, app(StayCalendarPublisher::class)->publierEnRetard());

        $this->assertSame("evt-{$this->reservation->id}", $this->reservation->fresh()->google_event_id);
    }

    public function test_le_rattrapage_ignore_ce_qui_est_deja_publie(): void
    {
        $this->reservation->forceFill([
            'status' => 'CONFIRMEE',
            'google_event_id' => 'evt123',
            'google_synced_at' => now(),
        ])->save();

        $this->assertSame(0, app(StayCalendarPublisher::class)->publierEnRetard());

        $this->assertSame([], $this->agenda->published);
    }

    public function test_une_prolongation_payee_pendant_une_panne_est_reportee_sans_doublon(): void
    {
        // Prolongation payee : le depart a change, l'evenement pas encore.
        $this->reservation->forceFill(['check_out' => '2026-09-15', 'google_event_id' => 'evt123', 'google_synced_at' => null])->save();
        $this->agenda->isDown = true;

        $this->assertFalse(app(StayCalendarPublisher::class)->publier($this->reservation));
        $this->assertSame('evt123', $this->reservation->fresh()->google_event_id);

        $this->agenda->isDown = false;
        $this->assertSame(1, app(StayCalendarPublisher::class)->publierEnRetard());
        $this->assertSame(0, app(StayCalendarPublisher::class)->publierEnRetard());

        $this->assertSame(
            [['reservation' => $this->reservation->id, 'event_id' => 'evt123', 'check_out' => '2026-09-15']],
            $this->agenda->published
        );
    }

    public function test_l_annulation_retire_l_evenement_de_l_agenda(): void
    {
        $this->reservation->forceFill(['google_event_id' => 'evt123'])->save();

        $this->assertTrue(app(StayCalendarPublisher::class)->retirer($this->reservation));

        $this->assertSame(['evt123'], $this->agenda->removed);

        $this->reservation->refresh();
        $this->assertNull($this->reservation->google_event_id);
    }

    public function test_une_suppression_refusee_garde_la_reference_pour_retenter(): void
    {
        $this->reservation->forceFill(['google_event_id' => 'evt123', 'google_ical_uid' => 'uid123'])->save();
        $this->agenda->isDown = true;

        $this->assertFalse(app(StayCalendarPublisher::class)->retirer($this->reservation));

        // Sans cette reference, l'evenement serait reimporte comme une
        // occupation exterieure et l'appartement resterait bloque.
        $this->reservation->refresh();
        $this->assertSame('evt123', $this->reservation->google_event_id);
        $this->assertSame('uid123', $this->reservation->google_ical_uid);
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

        $this->assertSame(1, app(StayCalendarPublisher::class)->retirerEnRetard());

        $this->assertSame(['evt123'], $this->agenda->removed);
        $this->assertNull($this->reservation->fresh()->google_event_id);
        $this->assertSame('evt456', $encoreValable->fresh()->google_event_id);
    }

    public function test_une_panne_de_l_agenda_ne_fait_pas_echouer_la_reservation(): void
    {
        $this->agenda->isDown = true;

        $this->assertFalse(app(StayCalendarPublisher::class)->publier($this->reservation));

        // La reservation reste confirmee : le client a paye, cela prime.
        $this->assertSame('CONFIRMEE', $this->reservation->fresh()->status);
    }

    /**
     * Nombre d'ecritures deja faites quand la reponse est prete.
     */
    private function compterLesEcrituresAvantReponse(?int &$avant): void
    {
        Event::listen(RequestHandled::class, function () use (&$avant): void {
            $avant = count($this->agenda->published) + count($this->agenda->removed);
        });
    }

    public function test_l_annulation_repond_avant_de_retirer_l_evenement(): void
    {
        Mail::fake();
        $this->reservation->forceFill(['google_event_id' => 'evt123'])->save();
        $this->compterLesEcrituresAvantReponse($avant);

        $reponse = $this->actingAsJwt($this->reservation->user)
            ->postJson("/api/reservations/{$this->reservation->id}/cancel", ['reason' => 'Voyage reporté'])
            ->assertOk();

        // Sans cet en-tete, `php artisan serve` ferait attendre le client quand meme.
        $reponse->assertHeader('Content-Length', (string) strlen($reponse->getContent()));
        $this->assertSame(0, $avant);
        $this->assertSame(['evt123'], $this->agenda->removed);
        $this->assertNull($this->reservation->fresh()->google_event_id);
    }

    public function test_le_paiement_verifie_repond_avant_de_publier_le_sejour(): void
    {
        Mail::fake();
        $this->reservation->update([
            'status' => 'VALIDEE_PAIEMENT_REQUIS',
            'stay_amount' => 90000,
            'approved_at' => now(),
            'payment_deadline' => now()->addHours(12),
        ]);
        $paiement = Payment::create([
            'reservation_id' => $this->reservation->id,
            'payment_method' => 'widget',
            'provider' => 'local',
            'transaction_id' => 'MANOIRAGENDA1',
            'provider_reference' => 'LOCAL-1',
            'payment_type' => Payment::TYPE_STAY,
            'status' => Payment::STATUS_PENDING,
            'amount' => 90000,
        ]);
        $this->actingAsJwt($this->reservation->user)->postJson("/api/payments/{$paiement->id}/submission")->assertOk();
        $this->compterLesEcrituresAvantReponse($avant);

        $this->actingAsJwt($this->reservation->user)
            ->postJson("/api/payments/{$paiement->id}/verify")
            ->assertOk();

        $this->assertSame(0, $avant);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame("evt-{$this->reservation->id}", $this->reservation->fresh()->google_event_id);
    }

    public function test_un_sejour_annule_avant_le_report_n_est_pas_publie(): void
    {
        app(StayCalendarPublisher::class)->reporterApresReponse($this->reservation);
        Reservation::whereKey($this->reservation->id)->update(['status' => 'ANNULEE']);
        defer()->invoke();

        $this->assertSame([], $this->agenda->published);
    }

    /**
     * Le piege principal : sans garde-fou, l'evenement que le site vient
     * d'ecrire revient par la copie de l'agenda et bloque l'appartement une
     * seconde fois, pour la meme reservation.
     */
    public function test_l_evenement_ecrit_par_le_site_n_est_pas_reimporte_comme_blocage(): void
    {
        $this->reservation->forceFill(['google_event_id' => 'evt123', 'google_ical_uid' => 'evt123@agenda.test'])->save();
        $this->agenda->copied = [1 => [
            FakeCalendarProvider::occupation('2026-09-10', '2026-09-13', 'evt123'),
            FakeCalendarProvider::occupation('2026-09-20', '2026-09-22', 'autre'),
        ]];

        app(CalendarSyncService::class)->synchroniser();

        $this->assertSame(['autre@agenda.test'], RoomBlock::where('room_id', $this->room->id)->pluck('external_id')->all());
    }
}
