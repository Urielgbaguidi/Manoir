<?php

namespace Tests\Feature;

use App\Models\StayVoucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Fixtures\PaysAStay;
use Tests\TestCase;

/** Paiement sans prestataire, celui du developpement. */
class LocalPaymentTest extends TestCase
{
    use PaysAStay;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->creerSejourAPayer();
    }

    public function test_un_paiement_prepare_reste_en_attente_jusqu_au_clic_du_client(): void
    {
        $paymentId = $this->preparer()
            ->assertCreated()
            ->assertJsonPath('local.opens_window', false)
            ->json('payment.id');

        $this->verifier($paymentId)->assertOk()->assertJsonPath('payment.status', 'pending');
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_paiement_envoye_confirme_le_sejour(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->actingAsJwt($this->client)->postJson("/api/payments/{$paymentId}/submission")->assertOk();

        $this->verifier($paymentId)
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame(1, StayVoucher::count());
    }
}
