<?php

namespace Tests\Feature;

use App\Contracts\Services\CalendarProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Fixtures\FakeCalendarProvider;
use Tests\TestCase;

/** Creation automatique des agendas : aucun agenda reel. */
class CreateCalendarsCommandTest extends TestCase
{
    use RefreshDatabase;

    private FakeCalendarProvider $agenda;

    protected function setUp(): void
    {
        parent::setUp();

        $this->agenda = new FakeCalendarProvider;
        $this->app->instance(CalendarProvider::class, $this->agenda);
    }

    public function test_un_agenda_par_appartement_est_cree_partage_et_range(): void
    {
        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])->assertSuccessful();

        $this->assertSame(range(1, 8), array_keys($this->agenda->calendars));
        $this->assertSame(array_fill_keys($this->agenda->calendars, ['equipe@example.com']), $this->agenda->shares);
    }

    public function test_relancer_la_commande_ne_cree_ni_ne_partage_rien_deux_fois(): void
    {
        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])->assertSuccessful();
        $agendas = $this->agenda->calendars;

        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])->assertSuccessful();

        $this->assertSame($agendas, $this->agenda->calendars);
        $this->assertSame(['equipe@example.com'], $this->agenda->shares['agenda1']);
    }

    public function test_un_refus_garde_ce_qui_est_cree(): void
    {
        $this->agenda->creationLimit = 3;

        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])
            ->expectsOutputToContain('Calendar usage limits exceeded.')
            ->assertFailed();

        $this->assertCount(3, $this->agenda->calendars);
    }

    public function test_un_agenda_deja_ouvert_est_garde(): void
    {
        $this->agenda->calendars = [1 => 'existant'];

        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])->assertSuccessful();

        $this->assertCount(8, $this->agenda->calendars);
        $this->assertSame('existant', $this->agenda->calendars[1]);
    }

    public function test_une_adresse_invalide_ne_cree_rien(): void
    {
        $this->artisan('calendar:create', ['email' => ['pas-une-adresse']])->assertFailed();

        $this->assertSame([], $this->agenda->calendars);
    }
}
