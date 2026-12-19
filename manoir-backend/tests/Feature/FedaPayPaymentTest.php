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
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Paiement FedaPay : transaction creee par le serveur, fenetre Checkout.js,
 * statut toujours relu aupres de FedaPay.
 *
 * Toutes les reponses FedaPay sont simulees : aucun appel reel n'est emis.
 */
class FedaPayPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://sandbox-api.fedapay.com/v1';

    private User $client;

    private Reservation $reservation;

    /** Statut et montant que FedaPay renvoie a la lecture de la transaction. */
    private string $statut = 'pending';

    private int $montant = 30000;

    private string $mode = 'mtn_open';

    private ?string $reference = null;

    private int $codeLecture = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payments.provider' => 'fedapay',
            'fedapay.environment' => 'sandbox',
            'fedapay.checkout_mode' => 'popup',
            'fedapay.base_url' => self::API,
            'fedapay.public_key' => 'pk_sandbox_phpunit',
            'fedapay.secret_key' => 'sk_sandbox_phpunit',
            'fedapay.webhook_secret' => 'wh_sandbox_phpunit',
        ]);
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

    /**
     * FedaPay simule : cree la transaction 4242, puis la renvoie avec le
     * statut et le montant choisis par le test.
     */
    private function fakeFedaPay(): void
    {
        Http::fake([
            self::API.'/transactions' => function (HttpRequest $request) {
                $this->reference ??= $request['merchant_reference'];

                return Http::response($this->transaction('pending'), 201);
            },
            self::API.'/transactions/4242' => fn () => Http::response(
                $this->codeLecture === 200 ? $this->transaction($this->statut) : [],
                $this->codeLecture
            ),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function transaction(string $statut): array
    {
        return ['v1/transaction' => [
            'klass' => 'v1/transaction',
            'id' => 4242,
            'reference' => 'trx_abc',
            'amount' => $this->montant,
            'status' => $statut,
            'mode' => $this->mode,
            'merchant_reference' => $this->reference,
        ]];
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
    private function verifier(int $paymentId, array $body = []): TestResponse
    {
        return $this->actingAsJwt($this->client)->postJson("/api/payments/{$paymentId}/verify", $body);
    }

    private function webhook(string $evenement = 'transaction.approved', int $id = 4242, ?string $secret = null, ?int $horodatage = null, string $hote = 'localhost'): TestResponse
    {
        $corps = json_encode(['name' => $evenement, 'object' => 'transaction', 'entity' => ['id' => $id, 'status' => 'approved', 'amount' => 30000]]);
        $horodatage ??= time();
        $signature = hash_hmac('sha256', $horodatage.'.'.$corps, $secret ?? 'wh_sandbox_phpunit');

        return $this->call('POST', "https://{$hote}/api/webhooks/fedapay", [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_FEDAPAY_SIGNATURE' => "t={$horodatage},s={$signature}",
        ], $corps);
    }

    public function test_le_serveur_cree_la_transaction_et_n_expose_que_la_cle_publique(): void
    {
        $this->fakeFedaPay();

        $response = $this->preparer()
            ->assertCreated()
            ->assertJsonPath('fedapay.public_key', 'pk_sandbox_phpunit')
            ->assertJsonPath('fedapay.environment', 'sandbox')
            ->assertJsonPath('fedapay.transaction_id', 4242)
            ->assertJsonPath('fedapay.payment_url', null)
            ->assertJsonPath('feexpay', null)
            ->assertJsonPath('payment.provider', 'fedapay');

        $this->assertStringNotContainsString('sk_sandbox', $response->getContent());

        $payment = Payment::sole();
        $this->assertSame('4242', $payment->provider_reference);
        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST'
            && $request->url() === self::API.'/transactions'
            && $request->header('Authorization')[0] === 'Bearer sk_sandbox_phpunit'
            && $request['amount'] === 30000
            && $request['currency'] === ['iso' => 'XOF']
            && $request['merchant_reference'] === $payment->transaction_id
            && $request['customer'] === [
                'firstname' => 'Awa',
                'lastname' => 'Kone Diallo',
                'email' => 'awa@example.com',
                'phone_number' => ['number' => '0197000000', 'country' => 'bj'],
            ]);
    }

    public function test_un_paiement_approuve_chez_fedapay_confirme_le_sejour(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'approved';

        $this->verifier($paymentId)
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('payment.channel', 'mtn')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame('4242', StayVoucher::sole()->transaction_reference);
    }

    public function test_un_succes_annonce_par_le_navigateur_ne_suffit_jamais(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');

        // Autre transaction et faux resultat envoyes par le client : ignores.
        $this->verifier($paymentId, ['transaction_id' => '9999', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
        Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), '9999'));
    }

    public function test_un_refus_est_un_echec_qui_peut_etre_retente(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'declined';

        $this->verifier($paymentId)
            ->assertJsonPath('payment.status', 'failed')
            ->assertJsonPath('payment.provider_status', 'DECLINED')
            ->assertJsonPath('reservation_status', 'VALIDEE_PAIEMENT_REQUIS');

        // Nouvel essai : meme paiement, meme transaction, donc pas de double debit.
        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('fedapay.transaction_id', 4242);
        Http::assertSentCount(3); // creation, puis deux lectures : aucune autre creation

        $this->statut = 'approved';
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'success');
        $this->assertSame(1, Payment::count());
        $this->assertNull(Payment::sole()->failure_reason);
    }

    public function test_un_nouvel_essai_en_cours_remet_le_paiement_en_attente(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'declined';
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'failed');

        $this->statut = 'pending';

        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');
    }

    #[DataProvider('sansPaiement')]
    public function test_quitter_ou_annuler_sans_payer_laisse_le_paiement_en_attente(string $statut): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = $statut;

        // Rien n'a ete soumis : ce n'est pas un echec.
        $this->verifier($paymentId, ['outcome' => 'failed'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('reservation_status', 'VALIDEE_PAIEMENT_REQUIS');

        // Reprise depuis le detail de la reservation : meme transaction.
        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('fedapay.transaction_id', 4242);

        // Le client avait tout de meme valide sur son telephone.
        $this->statut = 'approved';
        $this->webhook()->assertOk();
        $this->assertSame(Payment::STATUS_SUCCESS, Payment::sole()->status);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function sansPaiement(): array
    {
        // « Annuler » sur la page FedaPay laisse la transaction « pending ».
        return ['page quittee' => ['pending'], 'annule' => ['canceled']];
    }

    public function test_un_paiement_interrompu_est_repris_puis_confirme_par_le_webhook(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');

        // Connexion perdue : le client revient plus tard, rien n'a ete annonce.
        $this->travel(5)->hours();
        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('fedapay.transaction_id', 4242);
        $this->assertSame(1, Payment::count());

        $this->statut = 'approved';
        $this->webhook()->assertOk();

        // Ce que la page du client lit en arriere-plan.
        $this->actingAsJwt($this->client)->getJson("/api/payments/{$paymentId}/status")
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('voucher.id', StayVoucher::sole()->id);
    }

    public function test_une_annulation_annoncee_n_efface_pas_un_paiement_accepte(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'approved';

        $this->verifier($paymentId, ['outcome' => 'failed'])->assertJsonPath('payment.status', 'success');
        $this->verifier($paymentId, ['outcome' => 'failed'])->assertJsonPath('payment.status', 'success');
    }

    public function test_le_webhook_enregistre_le_refus_puis_le_paiement_accepte(): void
    {
        $this->fakeFedaPay();
        $this->preparer();

        $this->statut = 'declined';
        $this->webhook('transaction.declined')->assertOk();
        $this->assertSame(Payment::STATUS_FAILED, Payment::sole()->status);

        $this->statut = 'approved';
        $this->webhook()->assertOk();
        $this->assertSame(Payment::STATUS_SUCCESS, Payment::sole()->status);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
    }

    public function test_un_paiement_deja_accepte_n_est_pas_repropose(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'approved';

        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('fedapay', null);
    }

    public function test_une_transaction_expiree_est_remplacee(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'expired';

        $this->verifier($paymentId)->assertJsonPath('payment.status', 'failed');
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_montant_inferieur_ou_une_autre_reference_ne_valide_rien(): void
    {
        $this->fakeFedaPay();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'approved';

        $this->montant = 100;
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');

        $this->montant = 30000;
        $this->reference = 'MANOIR999AUTRE';
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_le_webhook_confirme_le_paiement_une_seule_fois(): void
    {
        $this->fakeFedaPay();
        $this->preparer();
        $this->statut = 'approved';

        $this->webhook()->assertOk()->assertJsonPath('ignored', false);
        $this->webhook()->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, Payment::sole()->status);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame(1, StayVoucher::count());
    }

    public function test_le_moyen_de_paiement_du_sandbox_est_enregistre(): void
    {
        $this->fakeFedaPay();
        $this->preparer();
        $this->statut = 'approved';
        $this->mode = 'momo_test';

        $this->webhook()->assertOk();

        $this->assertSame('momo_test', Payment::sole()->channel);
    }

    public function test_le_lien_de_facture_du_mail_ne_reprend_pas_l_adresse_du_webhook(): void
    {
        $this->fakeFedaPay();
        $this->preparer();
        $this->statut = 'approved';

        $this->webhook(hote: 'exemple.ngrok-free.dev')->assertOk();

        Mail::assertSent(ManoirNotificationMail::class, function (ManoirNotificationMail $mail): bool {
            if ($mail->actionLabel !== 'Télécharger ma facture') {
                return false;
            }
            $this->assertStringStartsWith(config('app.url').'/', $mail->actionUrl);
            $this->get($mail->actionUrl)->assertOk()->assertHeader('Content-Type', 'application/pdf');

            return true;
        });
    }

    public function test_le_webhook_ne_croit_pas_son_contenu_mais_fedapay(): void
    {
        $this->fakeFedaPay();
        $this->preparer();

        // L'evenement dit « approved », FedaPay dit encore « pending ».
        $this->webhook()->assertOk();

        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);
    }

    public function test_un_webhook_mal_signe_ou_rejoue_est_refuse(): void
    {
        $this->fakeFedaPay();
        $this->preparer();
        $this->statut = 'approved';

        $this->webhook(secret: 'mauvais')->assertStatus(401);
        $this->webhook(horodatage: time() - 600)->assertStatus(401);
        $this->postJson('/api/webhooks/fedapay', ['name' => 'transaction.approved'])->assertStatus(401);

        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);
    }

    public function test_le_webhook_demande_un_nouvel_envoi_si_fedapay_ne_repond_pas(): void
    {
        $this->fakeFedaPay();
        $this->preparer();
        $this->codeLecture = 500;

        $this->webhook()->assertStatus(503);
    }

    public function test_le_webhook_ignore_ce_qui_ne_concerne_pas_le_site(): void
    {
        Http::fake();

        $this->webhook(id: 777)->assertOk()->assertJsonPath('ignored', true);
        $this->webhook('customer.created')->assertOk()->assertJsonPath('ignored', true);

        Http::assertNothingSent();
    }

    public function test_un_numero_refuse_par_fedapay_n_empeche_pas_de_payer(): void
    {
        Http::fake([self::API.'/transactions' => function (HttpRequest $request) {
            $this->reference = $request['merchant_reference'];

            return isset($request['customer']['phone_number'])
                ? Http::response(['message' => 'Numero invalide'], 422)
                : Http::response($this->transaction('pending'), 201);
        }]);

        $this->preparer()->assertCreated()->assertJsonPath('fedapay.transaction_id', 4242);
    }

    public function test_fedapay_injoignable_ne_laisse_pas_de_fenetre_inutilisable(): void
    {
        Http::fake([self::API.'/*' => Http::response([], 503)]);

        $this->preparer()->assertStatus(502)->assertJsonMissingPath('fedapay');

        $this->assertNull(Payment::sole()->provider_reference);
    }

    public function test_des_cles_absentes_inversees_ou_du_mauvais_environnement_ferment_le_paiement(): void
    {
        Http::fake();

        foreach ([
            ['', ''],
            ['sk_sandbox_x', 'pk_sandbox_x'],
            ['pk_live_x', 'sk_live_x'],
        ] as [$publique, $secrete]) {
            config(['fedapay.public_key' => $publique, 'fedapay.secret_key' => $secrete]);

            $response = $this->preparer()->assertStatus(503);
            $this->assertStringNotContainsString('sk_', $response->getContent());
        }

        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }

    public function test_le_mode_page_renvoie_le_lien_de_paiement_fedapay(): void
    {
        config(['fedapay.checkout_mode' => 'page', 'app.frontend_url' => 'https://lemanoir.bj']);
        Http::fake([self::API.'/transactions/4242/token' => Http::response(['token' => 'abc', 'url' => 'https://sandbox-process.fedapay.com/abc'])]);
        $this->fakeFedaPay();

        $paymentId = $this->preparer()
            ->assertCreated()
            ->assertJsonPath('fedapay.payment_url', 'https://sandbox-process.fedapay.com/abc')
            ->json('payment.id');

        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::API.'/transactions'
            && $request['callback_url'] === "https://lemanoir.bj/espace-client/reservations?reservation={$this->reservation->id}&payment={$paymentId}");
    }

    public function test_un_lien_de_paiement_absent_ou_hors_de_fedapay_est_refuse(): void
    {
        config(['fedapay.checkout_mode' => 'page']);
        $lien = null;
        Http::fake([self::API.'/transactions/4242/token' => function () use (&$lien) {
            return Http::response(['url' => $lien], $lien ? 200 : 500);
        }]);
        $this->fakeFedaPay();

        foreach ([null, 'https://fedapay.com.pirate.example/abc', 'http://sandbox-process.fedapay.com/abc'] as $lien) {
            $this->preparer()->assertStatus(502)->assertJsonMissingPath('fedapay');
        }

        // La transaction ouverte reste la meme : aucun doublon.
        $this->assertSame('4242', Payment::sole()->provider_reference);
    }

    public function test_un_paiement_feexpay_en_cours_reste_suivi_apres_le_changement_de_prestataire(): void
    {
        config(['payments.provider' => 'feexpay', 'feexpay.mode' => 'LIVE', 'feexpay.base_url' => 'https://api-v2.feexpay.me']);
        Http::fake(['https://api-v2.feexpay.me/*' => fn () => Http::response([
            'reference' => 'fp-1', 'amount' => 30000, 'status' => 'SUCCESSFUL',
            'callback_info' => ['manoir_payment' => Payment::sole()->transaction_id],
        ])]);
        $paymentId = $this->preparer()->json('payment.id');

        config(['payments.provider' => 'fedapay']);

        $this->verifier($paymentId, ['transaction_id' => 'fp-1'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'success');
    }
}
