<?php

namespace Tests\Feature;

use App\Contracts\Services\GoogleProvider;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Connexion Google : l'identite vient du contrat, puis telephone
 * obligatoire avant tout acces a l'espace client.
 */
class GoogleAuthTest extends TestCase
{
    use RefreshDatabase;

    /** Google ne reconnait que ce jeton et ce code. */
    private function googleConnait(): void
    {
        $identite = ['sub' => '109876543210', 'email' => 'awa@gmail.com', 'name' => 'Awa Kone'];

        $this->mock(GoogleProvider::class, function (MockInterface $google) use ($identite): void {
            $google->allows('identityFromCredential')->andReturnUsing(fn (string $recu): ?array => $recu === 'jeton-valide' ? $identite : null);
            $google->allows('identityFromCode')->andReturnUsing(fn (string $recu): ?array => $recu === 'code-valide' ? $identite : null);
        });
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->googleConnait();
    }

    public function test_un_nouveau_compte_google_est_cree_verifie_et_sans_telephone(): void
    {
        $this->postJson('/api/auth/google', ['credential' => 'jeton-valide'])
            ->assertOk()
            ->assertJsonPath('user.email', 'awa@gmail.com')
            ->assertJsonPath('user.profile_completed', false)
            ->assertCookie((string) config('jwt.cookies.access'), null, false);

        $user = User::where('email', 'awa@gmail.com')->firstOrFail();
        $this->assertNotNull($user->email_verified_at);
        $this->assertSame('109876543210', $user->google_id);
        $this->assertNull($user->phone);
    }

    public function test_un_code_oauth_est_echange_cote_serveur_avant_la_connexion(): void
    {
        $this->postJson('/api/auth/google', ['code' => 'code-valide'], [
            'X-Requested-With' => 'XMLHttpRequest',
        ])
            ->assertOk()
            ->assertJsonPath('user.email', 'awa@gmail.com');
    }

    public function test_un_code_oauth_sans_en_tete_anti_csrf_est_refuse(): void
    {
        $this->postJson('/api/auth/google', ['code' => 'code-valide'])
            ->assertForbidden();
    }

    public function test_sans_telephone_l_espace_client_reste_bloque(): void
    {
        $user = User::factory()->fromGoogle()->create();

        $this->actingAsJwt($user)
            ->getJson('/api/reservations')
            ->assertForbidden()
            ->assertJsonPath('reason', 'phone_required');

        // La session et la saisie du telephone restent accessibles.
        $this->actingAsJwt($user)->getJson('/api/auth/session')->assertOk();
    }

    public function test_le_telephone_saisi_debloque_l_espace_client(): void
    {
        $user = User::factory()->fromGoogle()->create();

        $this->actingAsJwt($user)
            ->postJson('/api/user/phone', ['phone' => '+229 01 97 00 00 00', 'country' => 'bj'])
            ->assertOk()
            ->assertJsonPath('user.profile_completed', true);

        $this->assertSame('+2290197000000', $user->fresh()->phone);
        $this->actingAsJwt($user)->getJson('/api/reservations')->assertOk();
    }

    public function test_un_telephone_invalide_est_refuse(): void
    {
        $user = User::factory()->fromGoogle()->create();

        $this->actingAsJwt($user)
            ->postJson('/api/user/phone', ['phone' => 'abc', 'country' => 'BJ'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('phone');
    }

    public function test_une_identite_refusee_par_google_n_ouvre_aucun_compte(): void
    {
        $this->postJson('/api/auth/google', ['credential' => 'jeton-refuse'])->assertUnauthorized();
        $this->postJson('/api/auth/google', ['code' => 'code-refuse'], ['X-Requested-With' => 'XMLHttpRequest'])->assertUnauthorized();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_un_compte_non_confirme_cree_avec_l_adresse_perd_le_mot_de_passe_d_un_tiers(): void
    {
        $preouvert = User::factory()->unverified()->create(['email' => 'awa@gmail.com']);

        $this->postJson('/api/auth/google', ['credential' => 'jeton-valide'])->assertOk();

        $preouvert->refresh();
        $this->assertNull($preouvert->getAuthPassword());
        $this->assertNotNull($preouvert->email_verified_at);
        $this->assertSame('109876543210', $preouvert->google_id);
    }

    public function test_un_compte_cree_par_formulaire_ne_peut_pas_se_connecter_avec_google(): void
    {
        $manuel = User::factory()->create(['email' => 'awa@gmail.com']);

        $this->postJson('/api/auth/google', ['credential' => 'jeton-valide'])
            ->assertStatus(409)
            ->assertJsonPath('reason', 'password_account')
            ->assertCookieMissing((string) config('jwt.cookies.access'));

        $this->assertNull($manuel->fresh()->google_id);
        $this->assertDatabaseCount('auth_sessions', 0);
    }
}
