<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Contracts\View\View as ViewContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

/**
 * Rapport PDF des reservations choisies par l'administration.
 */
class AdminReservationReportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<int, int>
     */
    private function reservations(int $nombre): array
    {
        $client = User::factory()->create();
        $room = Room::where('apartment_number', 1)->firstOrFail();

        return array_map(fn (int $i): int => Reservation::create([
            'user_id' => $client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays($i * 3)->toDateString(),
            'check_out' => now()->addDays($i * 3 + 2)->toDateString(),
            'guests' => 1,
            'total_price' => 60000,
            'stay_amount' => 60000,
            'status' => 'EN_ATTENTE',
        ])->id, range(1, $nombre));
    }

    /**
     * @param  array<int, int>  $ids
     */
    private function requetesDuRapport(array $ids): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->postJson('/api/admin/reservations/report', ['reservation_ids' => $ids])->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    }

    public function test_le_rapport_garde_l_ordre_choisi_et_porte_le_logo(): void
    {
        $ids = array_reverse($this->reservations(3));
        $donnees = [];
        View::composer('admin.reservations-report', function (ViewContract $view) use (&$donnees): void {
            $donnees = $view->getData();
        });

        $this->actingAsJwt(User::factory()->admin()->create())
            ->postJson('/api/admin/reservations/report', ['reservation_ids' => $ids])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');

        $this->assertSame($ids, $donnees['reservations']->pluck('id')->all());
        $this->assertSame(180000, $donnees['stayTotal']);
        $this->assertSame(
            'data:image/jpeg;base64,'.base64_encode(file_get_contents(resource_path('images/logo.jpg'))),
            $donnees['logoDataUri']
        );
    }

    public function test_le_nombre_de_requetes_ne_depend_pas_du_nombre_de_reservations(): void
    {
        $ids = $this->reservations(8);
        $this->actingAsJwt(User::factory()->admin()->create());

        $this->assertSame($this->requetesDuRapport([$ids[0]]), $this->requetesDuRapport($ids));
    }

    public function test_une_reservation_inconnue_est_refusee(): void
    {
        $ids = [...$this->reservations(1), 999999];

        $this->actingAsJwt(User::factory()->admin()->create())
            ->postJson('/api/admin/reservations/report', ['reservation_ids' => $ids])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'reservation_ids' => 'Une des réservations demandées n\'existe pas. Actualisez la liste puis réessayez.',
            ]);
    }
}
