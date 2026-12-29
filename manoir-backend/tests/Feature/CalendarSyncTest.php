<?php

namespace Tests\Feature;

use App\Contracts\Services\CalendarProvider;
use App\Models\Room;
use App\Models\RoomBlock;
use App\Services\CalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Fixtures\FakeCalendarProvider;
use Tests\TestCase;

class CalendarSyncTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private FakeCalendarProvider $agenda;

    protected function setUp(): void
    {
        parent::setUp();

        // Les migrations creent deja les 8 appartements : en fabriquer un
        // neuvieme porterait le meme numero et fausserait la correspondance.
        $this->room = Room::where('apartment_number', 1)->firstOrFail();
        $this->agenda = new FakeCalendarProvider;
        $this->app->instance(CalendarProvider::class, $this->agenda);
    }

    private function noter(array ...$occupations): void
    {
        $this->agenda->copied = [1 => $occupations];
    }

    private function synchroniser(): array
    {
        return app(CalendarSyncService::class)->synchroniser();
    }

    public function test_un_evenement_devient_un_blocage(): void
    {
        $this->noter(FakeCalendarProvider::occupation('2099-08-07', '2099-08-09', 'e1'));

        $rapport = $this->synchroniser();

        $this->assertSame(1, $rapport['crees']);

        $bloc = RoomBlock::sole();
        $this->assertSame('2099-08-07', $bloc->starts_on->toDateString());
        $this->assertSame('2099-08-09', $bloc->ends_on->toDateString());
    }

    public function test_l_appartement_devient_indisponible(): void
    {
        $this->noter(FakeCalendarProvider::occupation('2099-08-07', '2099-08-09', 'e1'));
        $this->synchroniser();

        $this->assertFalse($this->room->isAvailableForDates('2099-08-07', '2099-08-09'));
        // Le client precedent part le 9 : la nuit du 9 reste louable.
        $this->assertTrue($this->room->isAvailableForDates('2099-08-09', '2099-08-11'));
    }

    public function test_la_synchronisation_est_idempotente(): void
    {
        $this->noter(FakeCalendarProvider::occupation('2099-08-07', '2099-08-09', 'e1'));

        $this->synchroniser();
        $second = $this->synchroniser();

        $this->assertSame(0, $second['crees']);
        $this->assertSame(1, RoomBlock::count());
    }

    public function test_un_evenement_deplace_met_a_jour_le_blocage(): void
    {
        $this->noter(FakeCalendarProvider::occupation('2099-08-07', '2099-08-09', 'e1'));
        $this->synchroniser();

        $this->noter(FakeCalendarProvider::occupation('2099-08-14', '2099-08-16', 'e1'));
        $rapport = $this->synchroniser();

        $this->assertSame(1, $rapport['majs']);
        $this->assertSame(1, RoomBlock::count());
        $this->assertSame('2099-08-14', RoomBlock::sole()->starts_on->toDateString());
    }

    public function test_un_evenement_supprime_libere_l_appartement(): void
    {
        $this->noter(FakeCalendarProvider::occupation('2099-08-07', '2099-08-09', 'e1'),
            FakeCalendarProvider::occupation('2099-09-01', '2099-09-02', 'e2'));
        $this->synchroniser();
        $this->assertSame(2, RoomBlock::count());

        // e2 a disparu de l'agenda.
        $this->noter(FakeCalendarProvider::occupation('2099-08-07', '2099-08-09', 'e1'));
        $rapport = $this->synchroniser();

        $this->assertSame(1, $rapport['supprimes']);
        $this->assertTrue($this->room->isAvailableForDates('2099-09-01', '2099-09-03'));
    }

    public function test_les_evenements_passes_sont_ignores(): void
    {
        $this->noter(FakeCalendarProvider::occupation('2020-01-01', '2020-01-04', 'vieux'));

        $rapport = $this->synchroniser();

        $this->assertSame(0, $rapport['crees']);
        $this->assertSame(1, $rapport['appartements'][1]['ignores']);
    }

    public function test_un_agenda_injoignable_n_efface_pas_les_blocages(): void
    {
        $this->noter(FakeCalendarProvider::occupation('2099-08-07', '2099-08-09', 'e1'));
        $this->synchroniser();

        $this->agenda->copied = [1 => new RuntimeException('Agenda injoignable.')];
        $rapport = $this->synchroniser();

        // Une panne de l'agenda ne doit pas rouvrir a la location un appartement occupe.
        $this->assertNotEmpty($rapport['erreurs']);
        $this->assertSame(1, RoomBlock::count());
        $this->assertFalse($this->room->isAvailableForDates('2099-08-07', '2099-08-09'));
    }

    public function test_le_titre_ne_decide_jamais_de_l_appartement(): void
    {
        $this->noter([...FakeCalendarProvider::occupation('2099-08-07', '2099-08-09'), 'summary' => 'Réservation du 2 du 7 au 9']);

        $this->synchroniser();

        $this->assertSame($this->room->id, RoomBlock::sole()->room_id);
    }

    public function test_l_agenda_general_est_signale_sans_rien_bloquer(): void
    {
        $this->noter(FakeCalendarProvider::occupation('2099-08-07', '2099-08-09'));
        $this->agenda->general = [
            [...FakeCalendarProvider::occupation('2099-08-08', '2099-08-10'), 'summary' => 'Batiment complet'],
            FakeCalendarProvider::occupation('2020-01-01', '2020-01-03'),
        ];

        $this->artisan('calendar:sync', ['--check' => true])
            ->expectsOutputToContain('Batiment complet')
            ->expectsOutputToContain('appartements deja bloques sur ces dates : 1')
            ->doesntExpectOutputToContain('2020-01-01')
            ->assertSuccessful();

        $this->assertSame(1, RoomBlock::count());
    }
}
