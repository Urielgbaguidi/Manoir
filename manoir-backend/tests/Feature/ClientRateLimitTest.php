<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Limites de frequence de l'espace client : un script est arrete, les autres
 * clients ne sont pas touches.
 */
class ClientRateLimitTest extends TestCase
{
    use RefreshDatabase;

    private const MESSAGE = "Vous avez fait trop d'essais. Réessayez dans une minute.";

    private User $client;

    private User $autre;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->client = User::factory()->create(['phone' => '+2290197000000']);
        $this->autre = User::factory()->create(['phone' => '+2290197000001']);
    }

    private function demander(User $client, int $dansJours)
    {
        return $this->actingAsJwt($client)->withIdempotencyKey()->postJson('/api/reservations', [
            'category_type' => 'vip',
            'check_in' => now()->addDays($dansJours)->toDateString(),
            'check_out' => now()->addDays($dansJours + 1)->toDateString(),
            'guests' => 1,
        ]);
    }

    public function test_cinq_demandes_par_minute_et_par_client(): void
    {
        // Creer puis annuler en boucle, comme un script.
        for ($i = 1; $i <= 5; $i++) {
            $this->demander($this->client, $i * 3)->assertCreated();
            Reservation::query()->update(['status' => 'ANNULEE']);
        }

        $this->demander($this->client, 30)
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', self::MESSAGE);
        $this->demander($this->autre, 30)->assertCreated();

        $this->travel(61)->seconds();
        $this->demander($this->client, 33)->assertCreated();
    }

    public function test_vingt_demandes_creees_par_jour_sans_compter_les_refus(): void
    {
        // Demandes refusees (dates passees) : elles ne comptent pas.
        for ($i = 0; $i < 10; $i++) {
            $this->demander($this->client, -5)->assertStatus(422);
        }
        for ($i = 1; $i <= 20; $i++) {
            $this->travel(61)->seconds();
            $this->demander($this->client, $i * 3)->assertCreated();
            Reservation::query()->update(['status' => 'ANNULEE']);
        }

        $this->travel(61)->seconds();
        $reponse = $this->demander($this->client, 90)->assertStatus(429);
        $this->assertStringContainsString('heures', $reponse->json('message'));

        $this->travel(1)->days();
        $this->demander($this->client, 90)->assertCreated();
    }

    public function test_dix_modifications_ou_annulations_par_minute(): void
    {
        $this->actingAsJwt($this->client);
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/reservations/999999/cancel')->assertNotFound();
        }

        $this->postJson('/api/reservations/999999/cancel')->assertStatus(429);
        $this->putJson('/api/reservations/999999')->assertStatus(429);
        $this->putJson('/api/extensions/999999')->assertStatus(429);
        $this->postJson('/api/extensions/999999/cancel')->assertStatus(429);
        // Consulter ses reservations reste possible.
        $this->getJson('/api/reservations')->assertOk();
    }

    public function test_vingt_pdf_par_minute(): void
    {
        $this->actingAsJwt($this->client);
        for ($i = 0; $i < 20; $i++) {
            $this->getJson('/api/vouchers/999999/pdf')->assertNotFound();
        }

        $this->getJson('/api/vouchers/999999/pdf')->assertStatus(429)->assertJsonPath('message', self::MESSAGE);
        $this->getJson('/api/reservations/999999/invoice-pdf?type=stay')->assertStatus(429);
    }

    public function test_disponibilites_limite_par_client_ou_plus_large_par_adresse(): void
    {
        $slug = Room::where('apartment_number', 1)->firstOrFail()->type;
        $url = "/api/room-categories/{$slug}/check-availability";

        $this->postJson($url)->assertHeader('X-RateLimit-Limit', 300);

        $this->actingAsJwt($this->client);
        for ($i = 0; $i < 60; $i++) {
            $this->postJson($url)->assertStatus(422);
        }
        $this->postJson($url)->assertStatus(429);

        // Meme adresse, autre client : non bloque.
        $this->actingAsJwt($this->autre)->postJson($url)->assertStatus(422);
    }
}
