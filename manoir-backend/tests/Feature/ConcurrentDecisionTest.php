<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayExtension;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Deux decisions au meme moment sur une reservation (paiement confirme,
 * annulation, validation, refus) : la premiere enregistree l'emporte, la
 * seconde ne l'ecrase jamais.
 */
class ConcurrentDecisionTest extends TestCase
{
    use RefreshDatabase;

    private Room $room;

    private User $client;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::preventStrayRequests();
        $this->room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create();
        $this->admin = User::factory()->admin()->create();
    }

    private function reservation(string $status, int $arriveeDans = 10): Reservation
    {
        return Reservation::create([
            'user_id' => $this->client->id,
            'room_id' => $this->room->id,
            'category_type' => $this->room->type,
            'check_in' => now()->addDays($arriveeDans)->toDateString(),
            'check_out' => now()->addDays($arriveeDans + 2)->toDateString(),
            'guests' => 1,
            'total_price' => 60000,
            'stay_amount' => 60000,
            'deposit_amount' => 0,
            'status' => $status,
            'payment_deadline' => $status === 'VALIDEE_PAIEMENT_REQUIS' ? now()->addHours(12) : null,
        ]);
    }

    /**
     * Un autre traitement modifie la ligne juste apres la premiere lecture.
     *
     * @param  class-string<Reservation|StayExtension>  $model
     * @param  array<string, mixed>  $changes
     */
    private function modifierApresLaPremiereLecture(string $model, array $changes): void
    {
        $done = false;

        $model::retrieved(function ($row) use (&$done, $changes): void {
            if (! $done) {
                $done = true;
                DB::table($row->getTable())->where('id', $row->getKey())->update($changes);
            }
        });
    }

    public function test_l_annulation_du_client_n_ecrase_pas_un_paiement_qui_vient_d_etre_confirme(): void
    {
        $reservation = $this->reservation('VALIDEE_PAIEMENT_REQUIS');
        $this->modifierApresLaPremiereLecture(Reservation::class, ['status' => 'SEJOUR_PAYE']);

        // Sejour desormais paye : l'annulation demande un motif.
        $this->actingAsJwt($this->client)
            ->postJson("/api/reservations/{$reservation->id}/cancel")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reason');

        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'SEJOUR_PAYE']);
    }

    public function test_le_refus_n_ecrase_pas_un_paiement_qui_vient_d_etre_confirme(): void
    {
        $reservation = $this->reservation('VALIDEE_PAIEMENT_REQUIS');
        $this->modifierApresLaPremiereLecture(Reservation::class, ['status' => 'SEJOUR_PAYE']);

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/reservations/{$reservation->id}/reject", ['admin_notes' => 'Travaux'])
            ->assertUnprocessable();

        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'SEJOUR_PAYE']);
        Mail::assertNothingSent();
    }

    public function test_la_validation_ne_ressuscite_pas_une_demande_que_le_client_vient_d_annuler(): void
    {
        $reservation = $this->reservation('EN_ATTENTE');
        $this->modifierApresLaPremiereLecture(Reservation::class, ['status' => 'ANNULEE']);

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/reservations/{$reservation->id}/approve")
            ->assertUnprocessable();

        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'ANNULEE']);
        Mail::assertNothingSent();
    }

    public function test_l_expiration_d_une_arrivee_passee_n_ecrase_pas_l_annulation_du_client(): void
    {
        $reservation = $this->reservation('EN_ATTENTE', -1);
        $this->modifierApresLaPremiereLecture(Reservation::class, ['status' => 'ANNULEE']);

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/reservations/{$reservation->id}/approve")
            ->assertUnprocessable();

        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'ANNULEE']);
    }

    public function test_une_demande_dont_le_client_vient_de_repousser_l_arrivee_n_expire_pas(): void
    {
        $reservation = $this->reservation('EN_ATTENTE', -1);
        $this->modifierApresLaPremiereLecture(Reservation::class, [
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
        ]);

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/reservations/{$reservation->id}/approve")
            ->assertOk()
            ->assertJsonPath('reservation.status', 'VALIDEE_PAIEMENT_REQUIS');
    }

    public function test_la_validation_controle_les_dates_que_le_client_vient_de_choisir(): void
    {
        // Tous les appartements de la categorie sont pris dans 30 jours.
        foreach (Room::where('type', $this->room->type)->get() as $room) {
            $this->reservation('SEJOUR_PAYE', 30)->update(['room_id' => $room->id]);
        }
        $reservation = $this->reservation('EN_ATTENTE', 10);
        $this->modifierApresLaPremiereLecture(Reservation::class, [
            'check_in' => now()->addDays(30)->toDateString(),
            'check_out' => now()->addDays(32)->toDateString(),
        ]);

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/reservations/{$reservation->id}/approve")
            ->assertUnprocessable();

        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'EN_ATTENTE']);
    }

    public function test_une_validation_attend_celle_en_cours_sur_un_autre_appartement_de_la_categorie(): void
    {
        $reservation = $this->reservation('EN_ATTENTE');
        $autre = Room::where('type', $this->room->type)->whereKeyNot($this->room->id)->firstOrFail();

        // Les deux pourraient se rabattre sur le meme appartement libre.
        config(['database.connections.autre_validation' => config('database.connections.'.config('database.default'))]);
        $connection = DB::connection('autre_validation');
        $connection->beginTransaction();

        try {
            $connection->table('rooms')->where('id', $autre->id)->lockForUpdate()->first();
            DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

            $this->actingAsJwt($this->admin)
                ->postJson("/api/admin/reservations/{$reservation->id}/approve")
                ->assertServerError();
        } finally {
            DB::statement('SET SESSION innodb_lock_wait_timeout = DEFAULT');
            $connection->rollBack();
            DB::purge('autre_validation');
        }

        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'EN_ATTENTE']);
    }

    public function test_le_refus_d_une_prolongation_n_ecrase_pas_son_paiement(): void
    {
        $reservation = $this->reservation('SEJOUR_PAYE', -1);
        $extension = StayExtension::create([
            'reservation_id' => $reservation->id,
            'user_id' => $this->client->id,
            'status' => StayExtension::STATUS_AWAITING_PAYMENT,
            'previous_check_out' => $reservation->check_out->toDateString(),
            'requested_check_out' => $reservation->check_out->copy()->addDays(2)->toDateString(),
            'nights' => 2,
            'price_per_night' => 30000,
            'amount' => 60000,
            'payment_deadline' => now()->addHours(6),
        ]);
        $this->modifierApresLaPremiereLecture(StayExtension::class, ['status' => StayExtension::STATUS_PAID]);

        $this->actingAsJwt($this->admin)
            ->postJson("/api/admin/extensions/{$extension->id}/reject", ['admin_notes' => 'Travaux'])
            ->assertUnprocessable();

        $this->assertDatabaseHas('stay_extensions', ['id' => $extension->id, 'status' => StayExtension::STATUS_PAID]);
    }

    public function test_deux_demandes_envoyees_au_meme_moment_n_en_creent_qu_une(): void
    {
        // L'autre demande est enregistree pendant l'attente du verrou.
        $done = false;
        DB::listen(function ($query) use (&$done): void {
            if (! $done && str_contains($query->sql, '`users`') && str_contains($query->sql, 'for update')) {
                $done = true;
                $this->reservation('EN_ATTENTE');
            }
        });

        $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson('/api/reservations', [
                'category_type' => $this->room->type,
                'room_id' => $this->room->id,
                'check_in' => now()->addDays(20)->toDateString(),
                'check_out' => now()->addDays(22)->toDateString(),
                'guests' => 1,
            ])
            ->assertConflict()
            ->assertJsonPath('existing_reservation_status', 'EN_ATTENTE');

        // Le refus annule aussi l'autre demande, simulee sur la meme connexion :
        // seule compte l'absence de la seconde.
        $this->assertDatabaseMissing('reservations', ['check_in' => now()->addDays(20)->toDateString()]);
    }
}
