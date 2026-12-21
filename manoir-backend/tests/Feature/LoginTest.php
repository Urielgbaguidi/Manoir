<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\VerifyEmailLinkNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_une_connexion_valide_ouvre_une_session_sans_jeton_dans_le_corps(): void
    {
        $user = User::factory()->create(['email' => 'client@manoir.test']);

        $this->postJson('/api/auth/login', ['email' => 'CLIENT@manoir.test ', 'password' => 'password'])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonMissingPath('token')
            ->assertJsonMissingPath('access_token')
            ->assertCookie((string) config('jwt.cookies.access'), null, false);

        $this->assertDatabaseHas('auth_sessions', ['user_id' => $user->id, 'revoked_at' => null]);
    }

    public function test_le_message_d_erreur_ne_revele_pas_si_le_compte_existe(): void
    {
        User::factory()->create(['email' => 'client@manoir.test']);

        $mauvaisMotDePasse = $this->postJson('/api/auth/login', ['email' => 'client@manoir.test', 'password' => 'faux12345']);
        $compteInconnu = $this->postJson('/api/auth/login', ['email' => 'inconnu@manoir.test', 'password' => 'faux12345']);

        $mauvaisMotDePasse->assertStatus(401);
        $compteInconnu->assertStatus(401)->assertJsonPath('message', $mauvaisMotDePasse->json('message'));
    }

    public function test_un_compte_non_verifie_recoit_un_nouveau_lien_de_confirmation(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create(['email' => 'client@manoir.test']);

        $this->postJson('/api/auth/login', ['email' => 'client@manoir.test', 'password' => 'password'])
            ->assertStatus(403)
            ->assertJsonPath('reason', 'email_not_verified')
            ->assertCookieMissing((string) config('jwt.cookies.access'));

        Notification::assertSentTo($user, VerifyEmailLinkNotification::class);
        $this->assertDatabaseCount('auth_sessions', 0);
    }

    public function test_un_compte_google_sans_mot_de_passe_ne_peut_pas_se_connecter_par_mot_de_passe(): void
    {
        User::factory()->fromGoogle()->create(['email' => 'google@manoir.test']);

        $this->postJson('/api/auth/login', ['email' => 'google@manoir.test', 'password' => 'nimportequoi'])
            ->assertStatus(401);
    }

    public function test_le_compte_est_bloque_temporairement_apres_des_echecs_repetes(): void
    {
        User::factory()->create(['email' => 'client@manoir.test']);

        // Contourne le limiteur par minute (6/min) pour atteindre le verrou par compte.
        $this->withoutMiddleware(ThrottleRequests::class);

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'client@manoir.test', 'password' => 'mauvais'.$i])
                ->assertStatus(401);
        }

        // Meme le bon mot de passe est refuse pendant le blocage.
        $this->postJson('/api/auth/login', ['email' => 'client@manoir.test', 'password' => 'password'])
            ->assertStatus(429)
            ->assertHeader('Retry-After');
    }

    public function test_un_tiers_ne_bloque_pas_la_connexion_du_proprietaire(): void
    {
        User::factory()->create(['email' => 'client@manoir.test']);
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->echouerDepuis('203.0.113.9', 6)->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->postJson('/api/auth/login', ['email' => 'client@manoir.test', 'password' => 'password'])
            ->assertOk();
    }

    public function test_une_attaque_depuis_de_nombreuses_adresses_finit_par_bloquer_le_compte(): void
    {
        User::factory()->create(['email' => 'client@manoir.test']);
        $this->withoutMiddleware(ThrottleRequests::class);

        for ($i = 1; $i <= 20; $i++) {
            $this->echouerDepuis("203.0.113.{$i}", 5)->assertStatus(401);
        }

        $this->echouerDepuis('198.51.100.7', 1)->assertStatus(429);
    }

    public function test_changer_d_adresse_ipv6_dans_le_meme_reseau_ne_contourne_pas_le_blocage(): void
    {
        User::factory()->create(['email' => 'client@manoir.test']);
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->echouerDepuis('2001:db8:1:2::1', 5)->assertStatus(401);

        $this->echouerDepuis('2001:db8:1:2:aaaa::9', 1)->assertStatus(429);
        $this->echouerDepuis('2001:db8:1:3::1', 1)->assertStatus(401);
    }

    /** Mauvais mots de passe envoyes depuis une adresse ; renvoie la derniere reponse. */
    private function echouerDepuis(string $ip, int $fois): TestResponse
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip]);

        for ($i = 0; $i < $fois; $i++) {
            $response = $this->postJson('/api/auth/login', ['email' => 'client@manoir.test', 'password' => 'mauvais'.$i]);
        }

        return $response;
    }

    public function test_la_connexion_est_limitee_par_minute(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->postJson('/api/auth/login', ['email' => 'x@manoir.test', 'password' => 'mauvais']);
        }

        $this->postJson('/api/auth/login', ['email' => 'x@manoir.test', 'password' => 'mauvais'])
            ->assertStatus(429);
    }

    public function test_l_inscription_est_limitee(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/register', []);
        }

        $this->postJson('/api/auth/register', [])->assertStatus(429);
    }

    public function test_la_reinitialisation_du_mot_de_passe_est_limitee(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/auth/forgot-password', ['email' => 'x@manoir.test']);
        }

        $this->postJson('/api/auth/forgot-password', ['email' => 'x@manoir.test'])->assertStatus(429);
    }
}
