<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Proofs pour l'audit OWASP. Chaque test exprime le comportement SECURISATEUR
 * attendu : il echoue aujourd'hui et passera une fois le correctif applique.
 * A conserver comme test de regression apres correction.
 */
class OwaspAuditProofTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A02 — TRUSTED_PROXIES=* par defaut : l'IP client (cle des limiteurs)
     * est controllee par l'attaquant via X-Forwarded-For.
     */
    public function test_spoofed_forwarded_for_must_not_reset_ip_rate_limit(): void
    {
        $payload = [
            'name' => 'Audit',
            'email' => 'pas-un-email',
            'password' => 'short',
            'password_confirmation' => 'short',
        ];
        $headers = ['HTTP_X_FORWARDED_FOR' => '203.0.113.10'];

        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables($headers)->postJson('/api/auth/register', $payload)->assertStatus(422);
        }

        $this->withServerVariables($headers)->postJson('/api/auth/register', $payload)->assertStatus(429);

        // Comportement attendu : changer l'en-tete ne doit pas donner un seau neuf.
        $this->withServerVariables(['HTTP_X_FORWARDED_FOR' => '203.0.113.11'])
            ->postJson('/api/auth/register', $payload)
            ->assertStatus(429);
    }

    /**
     * A01/A06 — Nommer un administrateur doit exiger une identite confirmee
     * recemment, comme inviter/revoquer un administrateur.
     */
    public function test_promoting_a_user_to_admin_requires_recent_authentication(): void
    {
        $superAdmin = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
        $target = User::factory()->create(['is_admin' => false]);
        $tokens = $this->openSession($superAdmin);
        $tokens->session->forceFill(['reauthenticated_at' => now()->subHour()])->save();

        $this->withToken($tokens->accessToken)
            ->putJson("/api/admin/users/{$target->id}/toggle-admin")
            ->assertForbidden()
            ->assertJsonPath('reason', 'reauthentication_required');

        $this->assertFalse((bool) $target->fresh()->is_admin);
    }

    /**
     * A01 (login CSRF) — Une requete cross-site ne doit pas pouvoir ouvrir
     * une session sur le domaine de l'API.
     */
    public function test_login_must_reject_a_cross_site_origin(): void
    {
        $this->withHeader('Origin', 'https://attacker.example')
            ->postJson('/api/auth/login', [
                'email' => 'attacker@manoir.test',
                'password' => 'mot-de-passe-attacker',
            ])
            ->assertForbidden();
    }
}
