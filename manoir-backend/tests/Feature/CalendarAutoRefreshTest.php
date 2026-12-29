<?php

namespace Tests\Feature;

use App\Contracts\Services\CalendarProvider;
use App\Models\RoomBlock;
use App\Services\CalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Fixtures\FakeCalendarProvider;
use Tests\TestCase;

/**
 * Le site se maintient a jour tout seul : l'hebergement ne fournit pas de
 * taches planifiees, la fraicheur vient donc des visites.
 */
class CalendarAutoRefreshTest extends TestCase
{
    use RefreshDatabase;

    private FakeCalendarProvider $agenda;

    protected function setUp(): void
    {
        parent::setUp();

        config(['calendar_sync.stale_after_minutes' => 15]);
        Cache::flush();

        $this->agenda = new FakeCalendarProvider;
        $this->agenda->copied = array_fill_keys([1, 2, 3], [FakeCalendarProvider::occupation('2099-08-07', '2099-08-09')]);
        $this->app->instance(CalendarProvider::class, $this->agenda);
    }

    /**
     * `terminating` ne s'execute qu'a la fin du cycle de vie de la requete :
     * en test, il faut le provoquer.
     */
    private function declencherEtTerminer(): void
    {
        app(CalendarSyncService::class)->synchroniserSiObsolete();
        $this->app->terminate();
    }

    public function test_des_donnees_fraiches_ne_declenchent_aucun_appel(): void
    {
        Cache::put('calendar-sync:last-full', now()->toIso8601String(), now()->addDay());

        $this->declencherEtTerminer();

        $this->assertSame([], $this->agenda->read);
    }

    public function test_une_visite_rafraichit_tous_les_agendas(): void
    {
        $this->declencherEtTerminer();

        $this->assertSame([1, 2, 3], $this->agenda->read);
    }

    public function test_la_synchronisation_est_horodatee(): void
    {
        $this->declencherEtTerminer();

        // Sans cet horodatage, chaque visite relancerait une synchronisation.
        $this->assertNotNull(Cache::get('calendar-sync:last-full'));
    }

    public function test_des_donnees_perimees_relancent_la_synchronisation(): void
    {
        Cache::put('calendar-sync:last-full', now()->subHour()->toIso8601String(), now()->addDay());

        $this->declencherEtTerminer();

        $this->assertSame([1, 2, 3], $this->agenda->read);
    }

    public function test_le_verrou_empeche_deux_synchros_simultanees(): void
    {
        Cache::lock('calendar-sync', 180)->get();

        app(CalendarSyncService::class)->synchroniserSiObsolete();
        $this->app->terminate();

        $this->assertSame([], $this->agenda->read);
    }

    public function test_le_rafraichissement_cree_bien_les_blocages(): void
    {
        $this->declencherEtTerminer();

        // Le meme evenement est dans les trois agendas : chacun est bloque.
        $this->assertSame(3, RoomBlock::distinct()->count('room_id'));
    }
}
