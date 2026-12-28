<?php

namespace Tests\Feature;

use App\Mail\ManoirNotificationMail;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayVoucher;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Paiement dans la fenetre du SDK JavaScript officiel FeexPay, pre-remplie
 * avec le compte du client.
 *
 * - LIVE : le SDK annonce une reference, le serveur la verifie sur la route
 *   de statut FeexPay (statut, montant, reference du paiement) ;
 * - SANDBOX : le SDK officiel simule le Mobile Money (transaction inconnue de
 *   FeexPay), son resultat est retenu ; une carte est verifiee comme en LIVE.
 *
 * Toutes les reponses FeexPay sont simulees : aucun appel reel n'est emis.
 */
class FeexPayPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const LIVE_STATUS_URL = 'https://api-v2.feexpay.me/api/transactions/public/single/status/*';

    private const SANDBOX_STATUS_URL = 'https://sandbox-api.feexpay.me/api/transactions/public/single/status/*';

    private User $client;

    private Reservation $reservation;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Mail::fake();

        $room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create([
            'name' => 'Awa Kone Diallo',
            'email' => 'awa@example.com',
            'phone' => '+2290197000000',
        ]);
        $this->reservation = Reservation::create([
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
    }

    private function enLive(): void
    {
        config([
            'feexpay.mode' => 'LIVE',
            'feexpay.base_url' => 'https://api-v2.feexpay.me',
            'feexpay.sdk_url' => 'https://api-v2.feexpay.me/feexpay-javascript-sdk/index.js',
        ]);
    }

    private function preparer(): TestResponse
    {
        return $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$this->reservation->id}/payments");
    }

    /**
     * @param  array<string, string>  $body
     */
    private function verifier(int $paymentId, array $body = ['transaction_id' => 'fp-ref-1']): TestResponse
    {
        return $this->actingAsJwt($this->client)->postJson("/api/payments/{$paymentId}/verify", $body);
    }

    /**
     * Reponse simulee de la route de statut FeexPay (LIVE).
     *
     * @param  array<string, mixed>  $overrides
     */
    private function fakeStatut(int $paymentId, string $status = 'SUCCESSFUL', array $overrides = []): void
    {
        Http::fake([
            self::LIVE_STATUS_URL => Http::response(array_merge([
                'reference' => 'fp-ref-1',
                'amount' => 30000,
                'status' => $status,
                'callback_info' => ['manoir_payment' => Payment::findOrFail($paymentId)->transaction_id],
                'reason' => '',
            ], $overrides)),
        ]);
    }

    public function test_la_preparation_renvoie_le_sdk_et_le_compte_du_client(): void
    {
        Http::fake();

        $response = $this->preparer()
            ->assertCreated()
            ->assertJsonPath('feexpay.sdk_url', '/feexpay-sdk/sandbox.js')
            ->assertJsonPath('feexpay.token', 'relais_manoir')
            ->assertJsonPath('feexpay.shop_id', 'shop_phpunit')
            ->assertJsonPath('feexpay.mode', 'SANDBOX')
            ->assertJsonPath('feexpay.amount', 30000)
            // Compte du client : pre-remplit la fenetre FeexPay.
            ->assertJsonPath('feexpay.customer.first_name', 'Awa')
            ->assertJsonPath('feexpay.customer.last_name', 'Kone Diallo')
            ->assertJsonPath('feexpay.customer.email', 'awa@example.com')
            ->assertJsonPath('feexpay.customer.phone', '0197000000');

        // La cle API reste sur le serveur.
        $this->assertStringNotContainsString('test_key_phpunit', $response->getContent());

        $payment = Payment::sole();
        $this->assertSame($payment->transaction_id, $response->json('feexpay.custom_id'));
        $this->assertSame($payment->transaction_id, $response->json('feexpay.callback_info.manoir_payment'));
        $this->assertLessThanOrEqual(40, mb_strlen($response->json('feexpay.description')));
        Http::assertNothingSent();
    }

    public function test_la_configuration_du_sdk_n_est_jamais_renvoyee_hors_preparation(): void
    {
        Http::fake();
        $paymentId = $this->preparer()->json('payment.id');

        $response = $this->actingAsJwt($this->client)->getJson("/api/payments/{$paymentId}/status")->assertOk();

        $this->assertStringNotContainsString('test_key_phpunit', $response->getContent());
    }

    public function test_en_live_le_script_officiel_est_utilise(): void
    {
        $this->enLive();
        Http::fake();

        $this->preparer()
            ->assertCreated()
            ->assertJsonPath('feexpay.mode', 'LIVE')
            ->assertJsonPath('feexpay.sdk_url', 'https://api-v2.feexpay.me/feexpay-javascript-sdk/index.js');
    }

    public function test_en_live_un_paiement_annonce_par_le_sdk_est_verifie_aupres_de_feexpay(): void
    {
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $this->fakeStatut($paymentId);

        // Le resultat annonce par le navigateur est ignore en LIVE.
        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame('fp-ref-1', StayVoucher::sole()->transaction_reference);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'GET'
            && $request->url() === 'https://api-v2.feexpay.me/api/transactions/public/single/status/fp-ref-1'
            && $request->header('Authorization')[0] === 'Bearer test_key_phpunit');
    }

    public function test_en_live_un_succes_annonce_mais_refuse_par_feexpay_n_est_pas_valide(): void
    {
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $this->fakeStatut($paymentId, 'FAILED', ['reason' => 'LOW_BALANCE_OR_PAYEE_LIMIT_REACHED_OR_NOT_ALLOWED']);

        $response = $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'failed');

        $this->assertStringNotContainsString('LOW_BALANCE', $response->getContent());
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_en_live_une_transaction_d_un_autre_paiement_est_refusee(): void
    {
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $this->fakeStatut($paymentId, 'SUCCESSFUL', ['callback_info' => ['manoir_payment' => 'MANOIR999AUTRE']]);

        $this->verifier($paymentId)->assertStatus(422);

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_en_live_un_succes_sans_notre_reference_est_a_verifier_par_l_administration(): void
    {
        config(['mail.admin_notification_address' => 'equipe@example.com']);
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $this->fakeStatut($paymentId, 'SUCCESSFUL', ['callback_info' => null]);

        $this->verifier($paymentId)->assertOk()->assertJsonPath('payment.status', 'pending');
        $this->verifier($paymentId)->assertOk();

        $this->assertSame(0, StayVoucher::count());
        $this->assertSame('REFERENCE_MISSING', Payment::sole()->provider_status);
        $this->assertNotSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        // Une seule alerte, meme si le client recharge la page.
        $this->assertCount(1, Mail::sent(ManoirNotificationMail::class, fn ($mail) => $mail->hasTo('equipe@example.com')
            && str_contains($mail->mailSubject, 'Paiement à vérifier')
            && $mail->details['Transaction à vérifier'] === 'fp-ref-1'));
    }

    public function test_en_live_un_montant_inferieur_ne_valide_pas_le_paiement(): void
    {
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $this->fakeStatut($paymentId, 'SUCCESSFUL', ['amount' => 10]);

        $this->verifier($paymentId)->assertOk()->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_en_live_un_paiement_en_attente_est_retrouve_au_rechargement(): void
    {
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $statut = fn (string $status) => [
            'reference' => 'fp-ref-1',
            'amount' => 30000,
            'status' => $status,
            'callback_info' => ['manoir_payment' => Payment::findOrFail($paymentId)->transaction_id],
        ];
        Http::fake([self::LIVE_STATUS_URL => Http::sequence()
            ->push($statut('PENDING'))
            ->push($statut('SUCCESSFUL'))]);

        $this->verifier($paymentId)->assertOk()->assertJsonPath('payment.status', 'pending');

        // Le client valide sur son telephone puis recharge la page.
        $this->preparer()
            ->assertCreated()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'success');
    }

    public function test_en_sandbox_le_resultat_simule_par_le_sdk_est_retenu(): void
    {
        Http::fake();
        $paymentId = $this->preparer()->json('payment.id');

        $this->verifier($paymentId, ['transaction_id' => 'ref_162672_363738_yEGZHZHzh', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            // Seul le Mobile Money est simule par le SDK.
            ->assertJsonPath('payment.method', 'MOBILE');

        $this->assertSame('SANDBOX', Payment::findOrFail($paymentId)->metadata['unverified_widget_result']);
    }

    public function test_le_moyen_de_paiement_vient_du_reseau_renvoye_par_la_fenetre_feexpay(): void
    {
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $this->fakeStatut($paymentId);

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'outcome' => 'success', 'network' => 'MTN'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('payment.channel', 'mtn')
            ->assertJsonPath('payment.method', 'MOBILE');
    }

    public function test_le_statut_feexpay_l_emporte_sur_le_reseau_annonce(): void
    {
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $this->fakeStatut($paymentId, 'SUCCESSFUL', ['description' => 'Paiement par carte bancaire VISA']);

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'outcome' => 'success', 'network' => 'MTN'])
            ->assertOk()
            ->assertJsonPath('payment.method', 'CARD');
    }

    public function test_un_paiement_deja_confirme_par_le_webhook_recoit_seulement_le_moyen_manquant(): void
    {
        Http::fake();
        $paymentId = $this->preparer()->json('payment.id');
        Payment::findOrFail($paymentId)->forceFill(['status' => Payment::STATUS_SUCCESS, 'paid_at' => now()])->save();

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'network' => 'BMO'])->assertJsonPath('payment.method', 'WALLET');
        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'network' => 'MTN'])->assertJsonPath('payment.method', 'WALLET');
    }

    public function test_un_reseau_inconnu_n_est_pas_enregistre(): void
    {
        $this->enLive();
        $paymentId = $this->preparer()->json('payment.id');
        $this->fakeStatut($paymentId);

        $this->verifier($paymentId, ['transaction_id' => 'fp-ref-1', 'outcome' => 'success', 'network' => '<b>test</b>'])
            ->assertOk()
            ->assertJsonPath('payment.channel', null)
            ->assertJsonPath('payment.method', null);
    }

    public function test_en_sandbox_une_carte_est_suivie_chez_feexpay_jusqu_a_sa_validation(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $statut = fn (string $status) => [
            'reference' => 'NrcVVshHPDWB',
            'amount' => 30000,
            'status' => $status,
            'callback_info' => ['manoir_payment' => Payment::findOrFail($paymentId)->transaction_id],
        ];
        Http::fake([self::SANDBOX_STATUS_URL => Http::sequence()
            ->push($statut('PENDING'))
            ->push($statut('PENDING'))
            ->push($statut('SUCCESSFUL'))]);

        // Page de carte ouverte : meme un succes annonce ne suffit pas.
        $this->verifier($paymentId, ['transaction_id' => 'NrcVVshHPDWB'])->assertJsonPath('payment.status', 'pending');
        $this->verifier($paymentId, ['transaction_id' => 'NrcVVshHPDWB', 'outcome' => 'success'])
            ->assertJsonPath('payment.status', 'pending');

        // Carte acceptee : connue sans que le client ait quitte la page de recu.
        $this->verifier($paymentId, ['transaction_id' => 'NrcVVshHPDWB'])
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame('NrcVVshHPDWB', StayVoucher::sole()->transaction_reference);
        $this->assertArrayNotHasKey('unverified_widget_result', (array) Payment::sole()->metadata);
    }

    public function test_en_sandbox_la_reference_factice_du_sdk_peut_servir_a_plusieurs_paiements(): void
    {
        Http::fake();
        $premier = $this->preparer()->json('payment.id');
        $this->verifier($premier, ['transaction_id' => 'ref_162672_363738_yEGZHZHzh', 'outcome' => 'success'])->assertOk();

        $autreReservation = $this->reservation->replicate()->fill([
            'check_in' => now()->addDays(20)->toDateString(),
            'check_out' => now()->addDays(22)->toDateString(),
        ]);
        $autreReservation->save();
        $autre = Payment::create([
            'reservation_id' => $autreReservation->id,
            'payment_method' => 'widget',
            'provider' => 'feexpay',
            'transaction_id' => 'MANOIRAUTRE',
            'idempotency_key' => (string) Str::uuid(),
            'payment_type' => Payment::TYPE_STAY,
            'status' => Payment::STATUS_PENDING,
            'amount' => 30000,
        ]);

        $this->verifier($autre->id, ['transaction_id' => 'ref_162672_363738_yEGZHZHzh', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'success');
    }

    public function test_en_sandbox_un_echec_annonce_par_le_sdk_est_enregistre(): void
    {
        Http::fake();
        $paymentId = $this->preparer()->json('payment.id');

        $this->verifier($paymentId, ['transaction_id' => 'ref-echec', 'outcome' => 'failed'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'failed');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_sans_cle_feexpay_le_paiement_est_indisponible(): void
    {
        config(['feexpay.api_key' => null]);

        $this->preparer()->assertStatus(503);

        $this->assertSame(0, Payment::count());
    }
}
