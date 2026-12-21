<?php

namespace Tests\Feature;

use App\Models\AuthSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Depannage d'un compte dont le telephone et les codes de secours sont perdus.
 */
class ResetTwoFactorCommandTest extends TestCase
{
    use RefreshDatabase;

    private const QUESTION = 'Retirer la double authentification de Awa Kone (awa@manoir.test) ?';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['name' => 'Awa Kone', 'email' => 'awa@manoir.test']);
        $this->openSession($this->admin);
    }

    public function test_la_commande_retire_la_2fa_et_deconnecte_les_appareils(): void
    {
        $this->artisan('auth:reset-two-factor', ['email' => 'AWA@manoir.test'])
            ->expectsConfirmation(self::QUESTION, 'yes')
            ->assertSuccessful();

        $this->assertFalse($this->admin->fresh()->hasTwoFactorEnabled());
        $this->assertSame(0, AuthSession::active()->count());
        // Le mot de passe suffit pour revenir, mais pas pour entrer dans l'administration.
        $this->postJson('/api/auth/login', ['email' => 'awa@manoir.test', 'password' => 'password'])->assertOk();
        $this->actingAsJwt($this->admin->fresh())
            ->getJson('/api/admin/reservations')
            ->assertForbidden()
            ->assertJsonPath('reason', 'two_factor_setup_required');
    }

    public function test_sans_confirmation_rien_ne_change(): void
    {
        $this->artisan('auth:reset-two-factor', ['email' => 'awa@manoir.test'])
            ->expectsConfirmation(self::QUESTION, 'no')
            ->assertFailed();

        $this->assertTrue($this->admin->fresh()->hasTwoFactorEnabled());
        $this->assertSame(1, AuthSession::active()->count());
    }

    public function test_une_adresse_inconnue_est_signalee(): void
    {
        $this->artisan('auth:reset-two-factor', ['email' => 'personne@manoir.test'])->assertFailed();
    }
}
