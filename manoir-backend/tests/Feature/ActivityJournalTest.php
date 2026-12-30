<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Reservation;
use App\Models\Review;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Journal d'activite : qui a change quoi, lisible par le super administrateur seulement. */
class ActivityJournalTest extends TestCase
{
    use RefreshDatabase;

    private User $chef;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->chef = User::factory()->admin()->create(['name' => 'Chef Manoir']);
        $this->chef->forceFill(['is_super_admin' => true])->save();
    }

    private function creerDemande(string $status = 'EN_ATTENTE'): Reservation
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();

        return Reservation::create([
            'user_id' => User::factory()->create()->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'guests' => 1,
            'total_price' => 170000,
            'stay_amount' => 170000,
            'status' => $status,
        ]);
    }

    public function test_un_refus_est_note_avec_son_auteur_et_l_ancien_statut(): void
    {
        $admin = User::factory()->admin()->create(['name' => 'Awa Kone']);
        $reservation = $this->creerDemande();

        $this->actingAsJwt($admin)
            ->postJson("/api/admin/reservations/{$reservation->id}/reject", ['admin_notes' => 'Appartement en travaux.'])
            ->assertOk();

        $this->actingAsJwt($this->chef)
            ->getJson('/api/admin/activities?status=RESERVATION&search=Awa')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.event', 'updated')
            ->assertJsonPath('data.0.type', 'RESERVATION')
            ->assertJsonPath('data.0.subject', $reservation->reference())
            ->assertJsonPath('data.0.author', ['name' => 'Awa Kone', 'is_admin' => true])
            ->assertJsonFragment(['field' => 'status', 'old' => 'EN_ATTENTE', 'new' => 'REFUSEE'])
            ->assertJsonFragment(['field' => 'admin_notes', 'old' => null, 'new' => 'Appartement en travaux.']);
    }

    public function test_un_avis_masque_est_note(): void
    {
        $review = Review::factory()->forReservation($this->creerDemande('LIBEREE'))->create();

        $this->actingAsJwt($this->chef)->postJson("/api/admin/reviews/{$review->id}/hide")->assertOk();

        $activity = Activity::where('subject_type', Review::class)->where('event', 'updated')->sole();
        $this->assertTrue($activity->causer->is($this->chef));
        $this->assertSame(['hidden_at'], array_keys($activity->properties['attributes']));
    }

    public function test_un_changement_sans_utilisateur_connecte_n_a_pas_d_auteur(): void
    {
        $reservation = $this->creerDemande();
        $reservation->update(['status' => 'ANNULEE']);

        $this->actingAsJwt($this->chef)
            ->getJson('/api/admin/activities?status=RESERVATION')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('data.0.author', null);
    }

    public function test_aucun_secret_du_compte_n_est_note(): void
    {
        $user = User::factory()->create();
        Activity::query()->delete();

        $user->forceFill([
            'password' => 'nouveau-mot-de-passe-1',
            'remember_token' => 'jeton',
            'two_factor_secret' => 'SECRET2FA',
            'google_id' => '1234567890',
        ])->save();
        $this->assertSame([], Activity::all()->toArray());

        $user->update(['name' => 'Nouveau Nom', 'password' => 'encore-un-autre-1']);
        $this->assertSame(['name'], array_keys(Activity::sole()->properties['attributes']));
    }

    public function test_un_appartement_supprime_garde_son_nom_dans_le_journal(): void
    {
        Room::where('apartment_number', 5)->firstOrFail()->delete();

        $this->actingAsJwt($this->chef)
            ->getJson('/api/admin/activities?status=APPARTEMENT')
            ->assertOk()
            ->assertJsonPath('data.0.event', 'deleted')
            ->assertJsonPath('data.0.subject', 'Appartement 1 Chambre');
    }

    public function test_un_administrateur_ordinaire_ne_voit_pas_le_journal(): void
    {
        $this->actingAsJwt(User::factory()->admin()->create())
            ->getJson('/api/admin/activities')
            ->assertNotFound();

        $this->actingAsJwt(User::factory()->create())
            ->getJson('/api/admin/activities')
            ->assertNotFound();
    }

    public function test_le_nettoyage_supprime_les_lignes_de_plus_d_un_an(): void
    {
        $this->creerDemande();
        Activity::query()->delete();
        $this->travel(-366)->days();
        $this->creerDemande();
        $this->travelBack();
        $recente = $this->creerDemande();

        $this->artisan('activitylog:clean', ['--force' => true])->assertSuccessful();

        $this->assertSame([$recente->id], Activity::where('subject_type', Reservation::class)->pluck('subject_id')->all());
        $this->assertTrue(Activity::where('created_at', '<', now()->subYear())->doesntExist());
    }
}
