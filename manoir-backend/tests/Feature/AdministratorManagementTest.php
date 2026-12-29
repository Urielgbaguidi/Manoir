<?php

namespace Tests\Feature;

use App\Exceptions\InvitationMustBeValid;
use App\Mail\ManoirNotificationMail;
use App\Models\AdminInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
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
        $this->superAdmin = User::factory()->superAdmin()->create();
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

    public function test_une_invitation_acceptee_au_meme_moment_ne_sert_pas_deux_fois(): void
    {
        [, $token] = AdminInvitation::issue('nouveau@example.com', 'Awa', 'Kone', User::factory()->create());

        // L'autre envoi se termine juste apres la premiere lecture.
        $done = false;
        AdminInvitation::retrieved(function (AdminInvitation $invitation) use (&$done): void {
            if (! $done) {
                $done = true;
                DB::table('admin_invitations')->where('id', $invitation->id)->delete();
            }
        });

        $this->accepter('nouveau@example.com', $token)
            ->assertNotFound()
            ->assertJsonPath('message', (new InvitationMustBeValid)->getMessage());

        $this->assertDatabaseMissing('users', ['email' => 'nouveau@example.com']);
    }

    public function test_une_invitation_ne_modifie_pas_un_compte_existant(): void
    {
        [, $token] = AdminInvitation::issue('client@example.com', 'Awa', 'Kone', User::factory()->create());
        $client = User::factory()->create(['email' => 'client@example.com']);

        $this->accepter('client@example.com', $token)->assertConflict();

        $this->assertFalse((bool) $client->fresh()->is_admin);
        $this->assertDatabaseMissing('admin_invitations', ['email' => 'client@example.com']);
    }

    private function accepter(string $email, string $token): TestResponse
    {
        return $this->postJson('/api/auth/invitations/accept', [
            'email' => $email,
            'token' => $token,
            'password' => 'motdepasse123',
            'password_confirmation' => 'motdepasse123',
        ]);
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

    public function test_retirer_les_droits_d_un_administrateur(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAsJwt($this->superAdmin)->postJson("/api/admin/administrators/{$admin->id}/revoke")->assertOk();

        $this->assertFalse((bool) $admin->fresh()->is_admin);
    }

    public function test_le_super_admin_ne_peut_pas_retirer_ses_propres_droits(): void
    {
        $this->actingAsJwt($this->superAdmin)
            ->postJson("/api/admin/administrators/{$this->superAdmin->id}/revoke")
            ->assertStatus(422);

        $this->assertTrue((bool) $this->superAdmin->fresh()->is_super_admin);
    }

    public function test_retirer_des_droits_exige_une_identite_confirmee_recemment(): void
    {
        $admin = User::factory()->admin()->create();
        $tokens = $this->openSession($this->superAdmin);
        $tokens->session->forceFill(['reauthenticated_at' => now()->subHour()])->save();

        $this->withToken($tokens->accessToken)
            ->postJson("/api/admin/administrators/{$admin->id}/revoke")
            ->assertForbidden()
            ->assertJsonPath('reason', 'reauthentication_required');

        $this->assertTrue((bool) $admin->fresh()->is_admin);
    }

    public function test_le_test_d_envoi_part_vers_le_super_admin(): void
    {
        $this->actingAsJwt($this->superAdmin)->postJson('/api/admin/administrators/test-mail')->assertOk();

        Mail::assertSent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo($this->superAdmin->email));
    }
}
