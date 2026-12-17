<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Creation automatique des agendas. Google est simule : aucun agenda reel.
 */
class CreateCalendarsCommandTest extends TestCase
{
    use RefreshDatabase;

    private string $fichier;

    /** @var array<string, array{description: string, partages: array<int, array<string, mixed>>}> */
    private array $agendas = [];

    /** Nombre de creations acceptees avant que Google refuse. */
    private int $limite = 100;

    protected function setUp(): void
    {
        parent::setUp();

        $dossier = storage_path('framework/testing');
        @mkdir($dossier, 0777, true);
        $this->fichier = $dossier.'/agendas-crees.json';
        @unlink($this->fichier);
        file_put_contents($dossier.'/faux-compte-creation.json', json_encode(['client_email' => 'test@exemple.iam.gserviceaccount.com', 'private_key' => 'cle de test']));

        config([
            'calendar_sync.write.credentials' => $dossier.'/faux-compte-creation.json',
            'calendar_sync.write.calendars_file' => $this->fichier,
        ]);
        Cache::put('google-calendar:access-token', 'jeton-de-test', 3600);
        Http::preventStrayRequests();
        Http::fake(['www.googleapis.com/*' => fn (HttpRequest $request) => $this->google($request)]);
    }

    private function google(HttpRequest $request): mixed
    {
        if (str_ends_with(strtok($request->url(), '?'), '/calendarList')) {
            return Http::response(['items' => collect($this->agendas)->map(fn ($a, $id) => ['id' => $id] + $a)->values()->all()]);
        }

        if (preg_match('#/calendars/([^/]+)/acl#', $request->url(), $trouve)) {
            $id = rawurldecode($trouve[1]);

            if ($request->method() === 'POST') {
                $this->agendas[$id]['partages'][] = $request->data();
            }

            return Http::response(['items' => $this->agendas[$id]['partages']]);
        }

        if (count($this->agendas) >= $this->limite) {
            return Http::response(['error' => ['message' => 'Calendar usage limits exceeded.']], 403);
        }

        $id = 'agenda'.(count($this->agendas) + 1).'@group.calendar.google.com';
        $this->agendas[$id] = ['description' => $request['description'], 'partages' => []];

        return Http::response(['id' => $id]);
    }

    public function test_un_agenda_par_appartement_est_cree_partage_et_range(): void
    {
        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])->assertSuccessful();

        $this->assertCount(8, $this->agendas);
        $this->assertSame(range(1, 8), array_keys(json_decode(file_get_contents($this->fichier), true)));
        foreach ($this->agendas as $agenda) {
            $this->assertSame([['role' => 'owner', 'scope' => ['type' => 'user', 'value' => 'equipe@example.com']]], $agenda['partages']);
        }
    }

    public function test_relancer_la_commande_ne_cree_ni_ne_partage_rien_deux_fois(): void
    {
        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])->assertSuccessful();
        // Autre serveur, ou fichier perdu : les agendas sont retrouves chez Google.
        unlink($this->fichier);

        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])->assertSuccessful();

        $this->assertCount(8, $this->agendas);
        $this->assertCount(1, $this->agendas['agenda1@group.calendar.google.com']['partages']);
        $this->assertFileExists($this->fichier);
    }

    public function test_un_refus_de_google_garde_ce_qui_est_cree(): void
    {
        $this->limite = 3;

        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])
            ->expectsOutputToContain('Calendar usage limits exceeded.')
            ->assertFailed();

        $this->assertCount(3, json_decode(file_get_contents($this->fichier), true));
    }

    public function test_un_agenda_deja_configure_est_garde(): void
    {
        $this->agendas['existant@group.calendar.google.com'] = ['description' => '', 'partages' => []];
        config(['calendar_sync.write.calendars' => [1 => 'existant@group.calendar.google.com']]);

        $this->artisan('calendar:create', ['email' => ['equipe@example.com']])->assertSuccessful();

        $this->assertCount(8, $this->agendas);
        $this->assertSame('existant@group.calendar.google.com', json_decode(file_get_contents($this->fichier), true)[1]);
    }

    public function test_une_adresse_invalide_n_appelle_pas_google(): void
    {
        $this->artisan('calendar:create', ['email' => ['pas-une-adresse']])->assertFailed();

        Http::assertNothingSent();
    }
}
