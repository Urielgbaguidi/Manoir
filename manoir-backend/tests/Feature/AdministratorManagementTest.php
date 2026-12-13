<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\AdminInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Section « Administrateurs » : reservee au super administrateur.
 */
class AdministratorManagementTest extends TestCase
{
    use RefreshDatabase;

    private User $superAdmin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->superAdmin = User::factory()->create(['is_admin' => true, 'is_super_admin' => true]);
    }

    /**
     * Jeton en clair du lien envoye dans le mail d'invitation.
     */
    private function tokenFromInvitationMail(string $email): string
    {
        $url = null;
        Mail::assertSent(ManoirNotificationMail::class, function (ManoirNotificationMail $mail) use ($email, &$url) {
            if (! $mail->hasTo($email)) {
                return false;
            }
            $url = $mail->actionUrl;

            return true;
        });

        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

        return (string) $query['token'];
    }

    public function test_un_administrateur_simple_ou_un_client_ne_voit_pas_la_section(): void
    {
        $admin = User::factory()->admin()->create();
        $client = User::factory()->create();

        $this->actingAsJwt($admin)->getJson('/api/admin/administrators')->assertNotFound();
        $this->actingAsJwt($admin)
            ->postJson('/api/admin/administrators/invitations', ['first_name' => 'Awa', 'last_name' => 'Kone', 'email' => 'awa@manoir.test'])
            ->assertNotFound();
        $this->actingAsJwt($client)->getJson('/api/admin/administrators')->assertNotFound();

        $this->assertDatabaseCount('admin_invitations', 0);
    }

    public function test_le_super_admin_voit_l_equipe_et_les_invitations_en_attente(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->create();
        AdminInvitation::factory()->create(['email' => 'attente@manoir.test', 'invited_by' => $this->superAdmin->id]);
        AdminInvitation::factory()->expired()->create(['email' => 'expiree@manoir.test', 'invited_by' => $this->superAdmin->id]);

        $this->actingAsJwt($this->superAdmin)
            ->getJson('/api/admin/administrators')
            ->assertOk()
            ->assertJsonCount(2, 'administrators')
            ->assertJsonPath('administrators.0.id', $this->superAdmin->id)
            ->assertJsonPath('administrators.0.is_self', true)
            ->assertJsonPath('administrators.1.id', $admin->id)
            ->assertJsonCount(1, 'invitations')
            ->assertJsonPath('invitations.0.email', 'attente@manoir.test');
    }

    public function test_une_invitation_envoie_un_lien_qui_cree_le_compte_administrateur(): void
    {
        $this->actingAsJwt($this->superAdmin)
            ->postJson('/api/admin/administrators/invitations', ['first_name' => 'Awa', 'last_name' => 'Kone', 'email' => 'Awa@Manoir.test'])
            ->assertCreated();

        $token = $this->tokenFromInvitationMail('awa@manoir.test');
        $this->assertDatabaseMissing('admin_invitations', ['token_hash' => $token]);

        $this->getJson('/api/auth/invitations?'.http_build_query(['email' => 'awa@manoir.test', 'token' => $token]))
            ->assertOk()
            ->assertJsonPath('first_name', 'Awa');

        $this->postJson('/api/auth/invitations/accept', [
            'email' => 'awa@manoir.test',
            'token' => $token,
            'password' => 'motdepasse123',
            'password_confirmation' => 'motdepasse123',
        ])->assertCreated()
            ->assertJsonPath('user.is_admin', true)
            ->assertCookie((string) config('jwt.cookies.access'), null, false);

        $user = User::where('email', 'awa@manoir.test')->sole();
        $this->assertSame('Awa Kone', $user->name);
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse((bool) $user->is_super_admin);
        $this->assertTrue(Hash::check('motdepasse123', $user->password));
        $this->assertDatabaseCount('admin_invitations', 0);
    }

    public function test_un_lien_d_invitation_expire_ou_faux_est_refuse(): void
    {
        $this->actingAsJwt($this->superAdmin)
            ->postJson('/api/admin/administrators/invitations', ['first_name' => 'Awa', 'last_name' => 'Kone', 'email' => 'awa@manoir.test'])
            ->assertCreated();
        $token = $this->tokenFromInvitationMail('awa@manoir.test');

        $accept = fn (string $value) => $this->postJson('/api/auth/invitations/accept', [
            'email' => 'awa@manoir.test',
            'token' => $value,
            'password' => 'motdepasse123',
            'password_confirmation' => 'motdepasse123',
        ]);

        $accept(str_repeat('a', 64))->assertNotFound();

        $this->travel(AdminInvitation::DUREE_HEURES + 1)->hours();
        $accept($token)->assertNotFound();

        $this->assertNull(User::where('email', 'awa@manoir.test')->first());
    }

    public function test_on_ne_peut_pas_inviter_une_adresse_deja_inscrite(): void
    {
        User::factory()->create(['email' => 'client@manoir.test']);

        $this->actingAsJwt($this->superAdmin)
            ->postJson('/api/admin/administrators/invitations', ['first_name' => 'Awa', 'last_name' => 'Kone', 'email' => 'client@manoir.test'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseCount('admin_invitations', 0);
    }

    public function test_promouvoir_puis_retirer_les_droits_d_un_compte(): void
    {
        $client = User::factory()->create(['name' => 'Marie Client']);

        $this->actingAsJwt($this->superAdmin)
            ->getJson('/api/admin/administrators/candidates?search=marie')
            ->assertOk()
            ->assertJsonPath('users.0.id', $client->id);

        $this->actingAsJwt($this->superAdmin)->postJson("/api/admin/administrators/{$client->id}/promote")->assertOk();
        $this->assertTrue((bool) $client->fresh()->is_admin);
        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($client->email));

        $this->actingAsJwt($this->superAdmin)->postJson("/api/admin/administrators/{$client->id}/revoke")->assertOk();
        $this->assertFalse((bool) $client->fresh()->is_admin);
    }

    public function test_le_super_admin_ne_peut_pas_retirer_ses_propres_droits(): void
    {
        $this->actingAsJwt($this->superAdmin)
            ->postJson("/api/admin/administrators/{$this->superAdmin->id}/revoke")
            ->assertStatus(422);

        $this->assertTrue((bool) $this->superAdmin->fresh()->is_super_admin);
    }

    public function test_donner_des_droits_exige_une_identite_confirmee_recemment(): void
    {
        $client = User::factory()->create();
        $tokens = $this->openSession($this->superAdmin);
        $tokens->session->forceFill(['reauthenticated_at' => now()->subHour()])->save();

        $this->withToken($tokens->accessToken)
            ->postJson("/api/admin/administrators/{$client->id}/promote")
            ->assertForbidden()
            ->assertJsonPath('reason', 'reauthentication_required');

        $this->assertFalse((bool) $client->fresh()->is_admin);
    }

    public function test_le_test_d_envoi_part_vers_le_super_admin(): void
    {
        $this->actingAsJwt($this->superAdmin)->postJson('/api/admin/administrators/test-mail')->assertOk();

        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->superAdmin->email));
    }
}
