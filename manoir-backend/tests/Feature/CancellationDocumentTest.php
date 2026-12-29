<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CancellationDocumentTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['SEJOUR_PAYE', 422])]
    #[TestWith(['ANNULEE', 200])]
    public function test_le_bon_d_annulation_n_existe_que_pour_une_reservation_annulee(string $status, int $attendu): void
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();
        $client = User::factory()->create();
        $reservation = Reservation::create([
            'user_id' => $client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays(5)->toDateString(),
            'check_out' => now()->addDays(7)->toDateString(),
            'guests' => 1,
            'total_price' => 60000,
            'status' => $status,
        ]);

        $this->actingAsJwt($client)
            ->getJson("/api/reservations/{$reservation->id}/invoice-pdf?type=cancellation")
            ->assertStatus($attendu);
    }

    #[TestWith([null, 422])]
    #[TestWith(['pending', 422])]
    #[TestWith(['success', 200])]
    public function test_la_facture_du_sejour_n_existe_qu_apres_un_paiement_confirme(?string $paiement, int $attendu): void
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();
        $client = User::factory()->create();
        $reservation = Reservation::create([
            'user_id' => $client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays(5)->toDateString(),
            'check_out' => now()->addDays(7)->toDateString(),
            'guests' => 1,
            'total_price' => 60000,
            'stay_amount' => 60000,
            'stay_invoice_number' => 'FAC-2026-00001',
            'status' => 'SEJOUR_PAYE',
        ]);

        if ($paiement) {
            Payment::create([
                'reservation_id' => $reservation->id,
                'provider' => 'feexpay',
                'transaction_id' => 'MANOIRTEST',
                'amount' => 60000,
                'payment_method' => 'feexpay',
                'payment_type' => 'stay',
                'status' => $paiement,
            ]);
        }

        $this->actingAsJwt($client)
            ->getJson("/api/reservations/{$reservation->id}/invoice-pdf?type=stay")
            ->assertStatus($attendu);
    }
}
