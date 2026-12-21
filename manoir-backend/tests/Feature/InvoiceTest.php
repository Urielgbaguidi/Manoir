<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayExtension;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Facture d'un paiement : seulement pour un paiement confirme, avec les nuits
 * qu'il a reglees et les vraies coordonnees du Manoir.
 */
class InvoiceTest extends TestCase
{
    use RefreshDatabase;

    /** Sejour du 8 au 12 decembre, 4 nuits a 30 000. */
    private function reservation(User $client): Reservation
    {
        $room = Room::where('apartment_number', 1)->firstOrFail();

        return Reservation::create([
            'user_id' => $client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => '2026-12-08',
            'check_out' => '2026-12-12',
            'guests' => 1,
            'total_price' => 120000,
            'stay_amount' => 120000,
            'deposit_amount' => 0,
            'status' => 'SEJOUR_PAYE',
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributs
     */
    private function paiement(Reservation $reservation, array $attributs = []): Payment
    {
        return Payment::create([
            'reservation_id' => $reservation->id,
            'payment_method' => 'widget',
            'provider' => 'feexpay',
            'transaction_id' => 'MANOIR'.fake()->unique()->randomNumber(8, true),
            'payment_type' => Payment::TYPE_STAY,
            'status' => Payment::STATUS_SUCCESS,
            'amount' => 120000,
            'paid_at' => '2026-12-07 09:30:00',
            ...$attributs,
        ]);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function statutsSansFacture(): array
    {
        return [
            'en attente' => [Payment::STATUS_PENDING],
            'en echec' => [Payment::STATUS_FAILED],
            'a rembourser' => [Payment::STATUS_TO_REFUND],
        ];
    }

    #[DataProvider('statutsSansFacture')]
    public function test_un_paiement_non_confirme_n_a_pas_de_facture(string $statut): void
    {
        $client = User::factory()->create();
        $paiement = $this->paiement($this->reservation($client), ['status' => $statut]);

        $this->actingAsJwt($client)->getJson("/api/payments/{$paiement->id}/invoice")
            ->assertUnprocessable()
            ->assertJsonPath('message', 'La facture sera disponible après la confirmation de votre paiement.')
            ->assertJsonMissingPath('invoice');
    }

    public function test_la_facture_porte_les_coordonnees_configurees_du_manoir(): void
    {
        config([
            'manoir.address' => 'Rue de la Pharmacie, Cotonou',
            'manoir.phones' => ['+229 0111111111', '+229 0122222222'],
        ]);
        $client = User::factory()->create();
        $paiement = $this->paiement($this->reservation($client));

        $this->actingAsJwt($client)->getJson("/api/payments/{$paiement->id}/invoice")
            ->assertOk()
            ->assertJsonPath('invoice.invoice_date', '07/12/2026 09:30')
            ->assertJsonPath('invoice.hotel.address', 'Rue de la Pharmacie, Cotonou')
            ->assertJsonPath('invoice.hotel.phone', '+229 0111111111 / +229 0122222222')
            ->assertJsonMissingPath('invoice.hotel.email');
    }

    public function test_apres_une_prolongation_chaque_facture_garde_ses_nuits_et_son_prix(): void
    {
        $client = User::factory()->create();
        $reservation = $this->reservation($client);
        $sejour = $this->paiement($reservation);
        $prolongation = StayExtension::create([
            'reservation_id' => $reservation->id,
            'user_id' => $client->id,
            'previous_check_out' => '2026-12-12',
            'requested_check_out' => '2026-12-14',
            'nights' => 2,
            'price_per_night' => 30000,
            'amount' => 60000,
            'status' => StayExtension::STATUS_PAID,
            'paid_at' => '2026-12-11 10:00:00',
        ]);
        $supplement = $this->paiement($reservation, [
            'stay_extension_id' => $prolongation->id,
            'payment_type' => Payment::TYPE_EXTENSION,
            'amount' => 60000,
        ]);
        $reservation->update(['check_out' => '2026-12-14', 'stay_amount' => 180000]);

        $this->actingAsJwt($client)->getJson("/api/payments/{$sejour->id}/invoice")
            ->assertOk()
            ->assertJsonPath('invoice.payment_type', 'Séjour')
            ->assertJsonPath('invoice.reservation.check_out', '12/12/2026')
            ->assertJsonPath('invoice.pricing.quantity', 4)
            ->assertJsonPath('invoice.pricing.unit_price', 30000);

        $this->getJson("/api/payments/{$supplement->id}/invoice")
            ->assertOk()
            ->assertJsonPath('invoice.payment_type', 'Prolongation de séjour')
            ->assertJsonPath('invoice.reservation.check_in', '12/12/2026')
            ->assertJsonPath('invoice.reservation.check_out', '14/12/2026')
            ->assertJsonPath('invoice.pricing.quantity', 2)
            ->assertJsonPath('invoice.pricing.unit_price', 30000)
            ->assertJsonPath('invoice.pricing.total', 60000);
    }

    public function test_un_client_ne_voit_pas_la_facture_d_un_autre(): void
    {
        $paiement = $this->paiement($this->reservation(User::factory()->create()));

        $this->actingAsJwt(User::factory()->create())
            ->getJson("/api/payments/{$paiement->id}/invoice")
            ->assertNotFound();
    }
}
