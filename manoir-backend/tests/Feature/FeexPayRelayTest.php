<?php

namespace Tests\Feature;

use App\Contracts\Services\PaymentRelay;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\PaymentException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Mockery;
use Mockery\MockInterface;
use Tests\Fixtures\FakePaymentProvider;
use Tests\Fixtures\PaysAStay;
use Tests\TestCase;

/** Appels de la fenetre FeexPay, transmis au relais du serveur. */
class FeexPayRelayTest extends TestCase
{
    use PaysAStay;
    use RefreshDatabase;

    private Payment $payment;

    private MockInterface $relais;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->creerSejourAPayer();
        $this->utiliser(new FakePaymentProvider('feexpay', alwaysReturnsReference: true));
        $this->preparer()->assertCreated();
        $this->payment = Payment::sole();
        $this->relais = $this->mock(PaymentRelay::class);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function envoyer(string $operation, array $body = [], ?User $user = null): TestResponse
    {
        return $this->actingAsJwt($user ?? $this->client)
            ->postJson("/api/payments/{$this->payment->id}/feexpay/{$operation}", $body);
    }

    private function cePaiement(): mixed
    {
        return Mockery::on(fn (Payment $payment): bool => $payment->is($this->payment));
    }

    public function test_la_reponse_du_relais_est_rendue_a_la_fenetre(): void
    {
        $this->relais->expects('send')
            ->with($this->cePaiement(), 'mobile', Mockery::on(fn (array $body): bool => $body['reseau'] === 'MTN'))
            ->andReturn(['status' => 200, 'body' => ['reference' => 'fp-1']]);
        $this->relais->expects('status')
            ->with($this->cePaiement(), 'fp-1')
            ->andReturn(['status' => 200, 'body' => ['status' => 'PENDING']]);

        $this->envoyer('mobile', ['reseau' => 'MTN'])->assertOk()->assertJsonPath('reference', 'fp-1');
        $this->actingAsJwt($this->client)->getJson("/api/payments/{$this->payment->id}/feexpay/status/fp-1")
            ->assertOk()
            ->assertJsonPath('status', 'PENDING');
    }

    public function test_rien_ne_part_pour_le_paiement_d_un_autre_ni_pour_une_operation_inconnue(): void
    {
        $this->relais->shouldNotReceive('send');

        $this->envoyer('mobile', ['reseau' => 'MTN'], User::factory()->create(['phone' => '+2290197000001']))->assertNotFound();
        $this->envoyer('payout')->assertNotFound();
    }

    public function test_une_cle_refusee_ne_passe_pas_pour_une_session_expiree(): void
    {
        $this->relais->expects('send')->andReturn(['status' => 401, 'body' => ['message' => 'Unauthorized']]);

        $this->envoyer('mobile', ['reseau' => 'MTN'])->assertStatus(422);
    }

    public function test_un_refus_du_relais_garde_son_code_et_son_message(): void
    {
        $this->relais->expects('send')->andThrow(new PaymentException('FeexPay ne répond pas.', 504));

        $this->envoyer('mobile', ['reseau' => 'MTN'])->assertStatus(504)->assertJsonPath('message', 'FeexPay ne répond pas.');
    }
}
