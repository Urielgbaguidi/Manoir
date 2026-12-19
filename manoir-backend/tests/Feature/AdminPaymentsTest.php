<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Paiements et factures vus par l'administration : listes completes,
 * recherche, filtres et PDF. Un client n'y a pas acces.
 */
class AdminPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['is_admin' => true]);
    }

    private function paiement(string $client, string $status = 'success', int $amount = 90000, ?string $paidAt = null): Payment
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();
        $reservation = Reservation::create([
            'user_id' => User::factory()->create(['name' => $client])->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays(5)->toDateString(),
            'check_out' => now()->addDays(8)->toDateString(),
            'guests' => 1,
            'total_price' => $amount,
            'stay_amount' => $amount,
            'status' => 'CONFIRMEE',
        ]);

        return Payment::create([
            'reservation_id' => $reservation->id,
            'payment_method' => 'mobile_money',
            'provider' => 'feexpay',
            'transaction_id' => 'MAN-'.$reservation->id,
            'payment_type' => Payment::TYPE_STAY,
            'status' => $status,
            'amount' => $amount,
            'metadata' => ['secret' => 'interne'],
            'paid_at' => $status === 'success' ? ($paidAt ?? now()) : null,
        ]);
    }

    private function facture(Payment $payment, string $number): StayVoucher
    {
        return StayVoucher::create([
            'payment_id' => $payment->id,
            'reservation_id' => $payment->reservation_id,
            'number' => $number,
            'transaction_reference' => $payment->transaction_id,
            'amount' => $payment->amount,
            'issued_at' => $payment->paid_at,
        ]);
    }

    public function test_l_administration_voit_les_paiements_de_tous_les_clients(): void
    {
        $paid = $this->paiement('Awa Kone');
        $voucher = $this->facture($paid, 'BS-2026-000001');
        $this->paiement('Marc Dossou', 'pending');

        $this->actingAsJwt($this->admin)->getJson('/api/admin/payments')
            ->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonMissing(['secret' => 'interne']);

        $this->actingAsJwt($this->admin)->getJson('/api/admin/payments?status=SUCCESS')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $paid->id)
            ->assertJsonPath('data.0.reservation.user.name', 'Awa Kone')
            ->assertJsonPath('data.0.voucher.id', $voucher->id);
    }

    public function test_la_recherche_trouve_un_paiement_par_client_transaction_facture_ou_reference(): void
    {
        $paid = $this->paiement('Awa Kone');
        $this->facture($paid, 'BS-2026-000001');
        $other = $this->paiement('Marc Dossou', 'pending');
        $other->reservation->forceFill(['created_at' => now()->subMonth()])->save();

        foreach (['awa', $paid->transaction_id, 'BS-2026-000001', $paid->reservation->reference()] as $search) {
            $this->actingAsJwt($this->admin)
                ->getJson('/api/admin/payments?'.http_build_query(['search' => $search]))
                ->assertOk()
                ->assertJsonPath('total', 1)
                ->assertJsonPath('data.0.id', $paid->id);
        }
    }

    public function test_les_paiements_se_filtrent_par_date_et_se_trient_par_montant(): void
    {
        $old = $this->paiement('Awa Kone', amount: 200000, paidAt: '2026-01-10 10:00:00');
        $recent = $this->paiement('Marc Dossou', amount: 50000, paidAt: '2026-02-10 10:00:00');

        $this->actingAsJwt($this->admin)->getJson('/api/admin/payments?date_from=2026-02-01&date_to=2026-02-10')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.id', $recent->id);

        $this->actingAsJwt($this->admin)->getJson('/api/admin/payments?sort=amount&direction=desc')
            ->assertOk()
            ->assertJsonPath('data.0.id', $old->id);

        $this->actingAsJwt($this->admin)->getJson('/api/admin/payments')
            ->assertOk()
            ->assertJsonPath('data.0.id', $recent->id);
    }

    public function test_l_administration_liste_les_factures_et_ouvre_leur_pdf(): void
    {
        $voucher = $this->facture($this->paiement('Awa Kone'), 'BS-2026-000001');
        $this->facture($this->paiement('Marc Dossou'), 'BS-2026-000002');

        $this->actingAsJwt($this->admin)->getJson('/api/admin/vouchers?search=awa')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('data.0.number', 'BS-2026-000001')
            ->assertJsonPath('data.0.reservation.user.name', 'Awa Kone');

        $response = $this->actingAsJwt($this->admin)->get("/api/admin/vouchers/{$voucher->id}/pdf")->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $response->getContent());
    }

    public function test_un_client_n_a_pas_acces_aux_paiements_ni_aux_factures_des_autres(): void
    {
        $voucher = $this->facture($this->paiement('Awa Kone'), 'BS-2026-000001');
        $client = User::factory()->create();

        foreach (['/api/admin/payments', '/api/admin/vouchers', "/api/admin/vouchers/{$voucher->id}/pdf"] as $url) {
            $status = $this->actingAsJwt($client)->getJson($url)->status();
            $this->assertContains($status, [403, 404], $url);
        }
    }
}
