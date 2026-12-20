<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\UserSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use RuntimeException;
use Tests\TestCase;

/** Reglages qui protegent le site une fois en ligne. */
class ProductionSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function adresseVue(string $appelant): string
    {
        Route::get('/adresse-vue', fn (Request $request) => $request->ip());

        return (string) $this->call('GET', '/adresse-vue', server: [
            'REMOTE_ADDR' => $appelant,
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
        ])->getContent();
    }

    public function test_un_appelant_hors_du_proxy_configure_ne_peut_pas_falsifier_son_adresse(): void
    {
        config(['trustedproxy.proxies' => '10.0.0.1']);

        $this->assertSame('203.0.113.9', $this->adresseVue('203.0.113.9'));
    }

    public function test_l_adresse_transmise_par_le_proxy_configure_est_acceptee(): void
    {
        config(['trustedproxy.proxies' => '10.0.0.1']);

        $this->assertSame('198.51.100.7', $this->adresseVue('10.0.0.1'));
    }

    public function test_les_comptes_de_demonstration_ne_sont_jamais_crees_en_production(): void
    {
        $this->app['env'] = 'production';

        try {
            $this->app->make(UserSeeder::class)->run();
            $this->fail('Le seeder aurait du refuser.');
        } catch (RuntimeException) {
            $this->assertSame(0, User::count());
        }
    }
}
