<?php

namespace Tests\Feature;

use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Delai de paiement depasse : la reservation expire, sauf si le paiement vient
 * d'etre confirme pendant la verification.
 */
class PaymentExpirationTest extends TestCase
{
    use RefreshDatabase;

    private function reservationEnRetard(): Reservation
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();

        return Reservation::create([
            'user_id' => User::factory()->create()->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays(5)->toDateString(),
            'check_out' => now()->addDays(7)->toDateString(),
            'guests' => 1,
            'total_price' => 60000,
            'stay_amount' => 60000,
            'deposit_amount' => 0,
            'status' => 'VALIDEE_PAIEMENT_REQUIS',
            'payment_deadline' => now()->subMinute(),
        ]);
    }

    /** Le paiement est confirme juste apres la lecture de la reservation. */
    private function payerDesLaLecture(): void
    {
        Reservation::retrieved(fn (Reservation $reservation) => DB::table('reservations')
            ->where('id', $reservation->id)
            ->update(['status' => 'SEJOUR_PAYE']));
    }

    public function test_la_commande_expire_une_reservation_non_payee_dans_le_delai(): void
    {
        $reservation = $this->reservationEnRetard();

        $this->artisan('reservations:check-expirations')->assertSuccessful();

        $this->assertSame('EXPIREE', $reservation->fresh()->status);
        $this->assertDatabaseHas('notifications', [
            'reservation_id' => $reservation->id,
            'type' => 'reservation_expired',
        ]);
    }

    public function test_la_commande_n_ecrase_pas_un_paiement_confirme_pendant_la_verification(): void
    {
        $reservation = $this->reservationEnRetard();
        $this->payerDesLaLecture();

        $this->artisan('reservations:check-expirations')->assertSuccessful();

        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'SEJOUR_PAYE']);
        $this->assertDatabaseMissing('notifications', [
            'reservation_id' => $reservation->id,
            'type' => 'reservation_expired',
        ]);
    }

    public function test_l_ouverture_d_une_reservation_n_ecrase_pas_un_paiement_confirme(): void
    {
        $reservation = $this->reservationEnRetard();
        $this->payerDesLaLecture();

        $lue = Reservation::findOrFail($reservation->id);

        $this->assertFalse($lue->expireIfPaymentDeadlinePassed());
        $this->assertSame('SEJOUR_PAYE', $lue->status);
        $this->assertDatabaseHas('reservations', ['id' => $reservation->id, 'status' => 'SEJOUR_PAYE']);
    }
}
