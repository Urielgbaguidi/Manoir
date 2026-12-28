<?php

namespace Tests\Feature;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Relais entre la fenetre FeexPay et l'API FeexPay : la cle reste sur le
 * serveur, qui impose le montant, la devise et la reference.
 */
class FeexPayRelayTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api-v2.feexpay.me/api/transactions';

    private User $client;

    private Payment $payment;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();
        config(['feexpay.mode' => 'LIVE', 'feexpay.base_url' => 'https://api-v2.feexpay.me']);

        $room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create(['phone' => '+2290197000000']);
        $reservation = Reservation::create([
            'user_id' => $this->client->id,
            'room_id' => $room->id,
            'category_type' => $room->type,
            'check_in' => now()->addDays(10)->toDateString(),
            'check_out' => now()->addDays(12)->toDateString(),
            'guests' => 1,
            'total_price' => 30000,
            'stay_amount' => 30000,
            'deposit_amount' => 0,
            'status' => 'VALIDEE_PAIEMENT_REQUIS',
            'approved_at' => now(),
            'payment_deadline' => now()->addHours(12),
        ]);
        $this->actingAsJwt($this->client)->withIdempotencyKey()
            ->postJson("/api/reservations/{$reservation->id}/payments")
            ->assertCreated()
            ->assertJsonPath('feexpay.token', 'fp_relais_manoir');
        $this->payment = Payment::sole();
    }

    private function declarerEnvoi(): void
    {
        $this->actingAsJwt($this->client)->postJson("/api/payments/{$this->payment->id}/submission")->assertOk();
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function envoyer(string $operation, array $body = [], ?User $user = null): TestResponse
    {
        return $this->actingAsJwt($user ?? $this->client)
            ->postJson("/api/payments/{$this->payment->id}/feexpay/{$operation}", $body);
    }

    public function test_le_serveur_ajoute_la_cle_et_impose_montant_devise_et_reference(): void
    {
        Http::fake([self::API.'/requesttopay/integration' => Http::response(['reference' => 'fp-1', 'status' => 'PENDING'])]);
        $this->declarerEnvoi();

        $this->envoyer('mobile', [
            'phoneNumber' => '2290197000000',
            'reseau' => 'MTN',
            'otp' => '',
            // Valeurs falsifiees dans le navigateur.
            'amount' => 100,
            'currency' => 'NGN',
            'shop' => 'autre-boutique',
            'token' => 'fp_vole',
            'callback_info' => ['manoir_payment' => 'MANOIRAUTRE'],
            'custom_id' => 'MANOIRAUTRE',
        ])->assertOk()->assertJsonPath('reference', 'fp-1');

        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('Authorization', 'Bearer test_key_phpunit')
            && $request->data() == [
                'phoneNumber' => '2290197000000',
                'reseau' => 'MTN',
                'otp' => '',
                'amount' => 30000,
                'currency' => 'XOF',
                'shop' => 'shop_phpunit',
                'callback_info' => ['manoir_payment' => $this->payment->transaction_id],
                'custom_id' => $this->payment->transaction_id,
            ]);
    }

    public function test_une_carte_renvoie_la_page_de_paiement(): void
    {
        Http::fake([self::API.'/public/requesttopay/init' => Http::response(['reference' => 'fp-2', 'payment_url' => 'https://carte.feexpay.me/x'])]);
        $this->declarerEnvoi();

        $this->envoyer('card', ['first_name' => 'AWA', 'amount' => 30000])
            ->assertOk()
            ->assertJsonPath('payment_url', 'https://carte.feexpay.me/x');
    }

    public function test_rien_ne_part_sans_envoi_declare_ni_pour_le_paiement_d_un_autre(): void
    {
        Http::fake();
        $this->envoyer('mobile', ['reseau' => 'MTN'])->assertStatus(422);

        $this->declarerEnvoi();
        $this->envoyer('mobile', ['reseau' => 'MTN'], User::factory()->create(['phone' => '+2290197000001']))->assertNotFound();
        $this->envoyer('payout', [])->assertNotFound();

        Http::assertNothingSent();
    }

    #[DataProvider('reseauxEnNairas')]
    public function test_un_paiement_en_nairas_est_refuse(string $reseau): void
    {
        Http::fake();
        $this->declarerEnvoi();

        $this->envoyer('mobile', ['reseau' => $reseau])->assertStatus(422);
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reseauxEnNairas(): array
    {
        return ['virement' => ['BANK TRANSFER NG'], 'banque' => ['PAY WITH BANK NG'], 'ussd' => ['USSD'], 'enaira' => ['ENAIRA']];
    }

    public function test_un_client_ne_suit_que_ses_propres_transactions(): void
    {
        Http::fake([
            self::API.'/public/requesttopay/bmo' => Http::response(['reference' => 'bmo-1', 'status' => 'PENDING']),
            self::API.'/public/requesttopay/bmo/confirm' => Http::response(['status' => 'SUCCESSFUL']),
            self::API.'/public/single/status/bmo-1' => Http::response(['status' => 'PENDING']),
        ]);
        $this->declarerEnvoi();
        $statut = fn (string $reference) => $this->actingAsJwt($this->client)
            ->getJson("/api/payments/{$this->payment->id}/feexpay/status/{$reference}");

        $statut('bmo-1')->assertNotFound();
        $this->envoyer('bmo-confirm', ['reference' => 'bmo-1', 'otp' => '1234'])->assertNotFound();

        $this->envoyer('bmo', ['phoneNumber' => '2290197000000'])->assertOk();
        $statut('bmo-1')->assertOk()->assertJsonPath('status', 'PENDING');
        $statut('transaction-d-un-autre')->assertNotFound();
        $this->envoyer('bmo-confirm', ['reference' => 'bmo-1', 'otp' => '1234'])->assertOk();

        Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/bmo/confirm')
            && $request->data() == ['reference' => 'bmo-1', 'otp' => '1234']);
    }

    public function test_un_montant_dans_une_autre_devise_ne_confirme_pas_le_sejour(): void
    {
        $statut = fn (string $devise) => [
            'reference' => 'fp-1',
            'amount' => 30000,
            'currency' => $devise,
            'status' => 'SUCCESSFUL',
            'callback_info' => ['manoir_payment' => $this->payment->transaction_id],
        ];
        Http::fake([self::API.'/public/single/status/*' => Http::sequence()->push($statut('NGN'))->push($statut('XOF'))]);
        $verifier = fn () => $this->actingAsJwt($this->client)
            ->postJson("/api/payments/{$this->payment->id}/verify", ['transaction_id' => 'fp-1']);

        $verifier()->assertJsonPath('payment.status', 'pending');
        $verifier()->assertJsonPath('payment.status', 'success');
    }

    public function test_une_cle_refusee_par_feexpay_ne_passe_pas_pour_une_session_expiree(): void
    {
        Http::fake([self::API.'/*' => Http::response(['message' => 'Unauthorized'], 401)]);
        $this->declarerEnvoi();

        $this->envoyer('mobile', ['reseau' => 'MTN'])->assertStatus(422);
        Http::assertSentCount(1);
    }

    public function test_feexpay_injoignable_n_est_jamais_reessaye(): void
    {
        $appels = 0;
        Http::fake(function () use (&$appels) {
            $appels++;

            throw new ConnectionException('delai depasse');
        });
        $this->declarerEnvoi();

        $this->envoyer('mobile', ['reseau' => 'MTN'])->assertStatus(504);
        $this->assertSame(1, $appels);
    }
}
