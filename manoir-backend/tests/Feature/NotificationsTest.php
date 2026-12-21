<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use App\Services\ReservationNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * La cloche du site relit les notifications toutes les 30 secondes : elle ne doit
 * ni reecrire les textes, ni multiplier les requetes.
 */
class NotificationsTest extends TestCase
{
    use RefreshDatabase;

    private function reservation(User $client, string $statut): Reservation
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();

        return Reservation::create([
            'user_id' => $client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays(5)->toDateString(),
            'check_out' => now()->addDays(8)->toDateString(),
            'guests' => 1,
            'total_price' => 90000,
            'stay_amount' => 90000,
            'deposit_amount' => 0,
            'status' => $statut,
        ]);
    }

    private function requetesDeLaCloche(User $client): int
    {
        // Premiere lecture : elle cree les notifications manquantes.
        $this->actingAsJwt($client)->getJson('/api/notifications')->assertOk();

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->getJson('/api/notifications')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_ouvrir_la_cloche_garde_l_heure_limite_de_paiement_annoncee(): void
    {
        $client = User::factory()->create();
        $texte = 'Votre demande est validée. Réglez votre séjour avant le 21/12/2026 à 22:56.';
        ReservationNotificationService::sendOnce(
            $this->reservation($client, 'VALIDEE_PAIEMENT_REQUIS'),
            'reservation_approved',
            $texte
        );

        $this->actingAsJwt($client)->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonCount(1, 'notifications')
            ->assertJsonPath('notifications.0.content', $texte);
    }

    public function test_la_cloche_ajoute_une_seule_fois_la_fin_de_sejour_et_l_expiration(): void
    {
        $client = User::factory()->create();
        $this->reservation($client, 'LIBEREE');
        $this->reservation($client, 'EXPIREE');

        $this->actingAsJwt($client)->getJson('/api/notifications')->assertOk();
        $this->getJson('/api/notifications')->assertOk()->assertJsonPath('unread_count', 2);

        $this->assertEqualsCanonicalizing(
            ['stay_released', 'reservation_expired'],
            Notification::pluck('type')->all()
        );
    }

    public function test_le_nombre_de_requetes_de_la_cloche_ne_depend_pas_du_nombre_de_reservations(): void
    {
        $nouveau = User::factory()->create();
        $habitue = User::factory()->create();
        $this->reservation($nouveau, 'LIBEREE');
        foreach (range(1, 6) as $ignore) {
            $this->reservation($habitue, 'LIBEREE');
        }

        $this->assertSame($this->requetesDeLaCloche($nouveau), $this->requetesDeLaCloche($habitue));
    }
}
