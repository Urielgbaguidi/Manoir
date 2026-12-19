<?php

namespace Tests\Feature;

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
 * Paiement Moneroo : paiement cree par le serveur, page hebergee, statut
 * toujours relu aupres de Moneroo.
 *
 * Toutes les reponses Moneroo sont simulees : aucun appel reel n'est emis.
 */
class MonerooPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.moneroo.io/v1';

    private User $client;

    private Reservation $reservation;

    /** Ce que Moneroo renvoie a la lecture du paiement. */
    private string $statut = 'initiated';

    private int $montant = 30000;

    private string $devise = 'XOF';

    private string $environnement = 'sandbox';

    private string $methode = 'mtn_bj';

    private ?string $reference = null;

    private int $codeLecture = 200;

    private ?string $lien = null;

    private bool $telephoneRefuse = false;

    /** Nombre de paiements crees chez Moneroo (py_1, py_2...). */
    private int $creations = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.frontend_url' => 'https://lemanoir.bj',
            'payments.provider' => 'moneroo',
            'moneroo.sandbox' => true,
            'moneroo.currency' => 'XOF',
            'moneroo.base_url' => self::API,
            'moneroo.secret_key' => 'moneroo_phpunit',
            'moneroo.webhook_secret' => 'moneroo_webhook_phpunit',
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

    private function fakeMoneroo(): void
    {
        Http::fake([
            self::API.'/payments/initialize' => function (HttpRequest $request) {
                if ($this->telephoneRefuse && isset($request['customer']['phone'])) {
                    return Http::response(['message' => 'Invalid phone', 'data' => null, 'errors' => []], 422);
                }

                $this->reference = $request['metadata']['manoir_payment'];
                $this->creations++;

                return Http::response(['message' => 'ok', 'errors' => null, 'data' => [
                    'id' => "py_{$this->creations}",
                    'checkout_url' => $this->lien ?? "https://checkout.moneroo.io/py_{$this->creations}",
                ]], 201);
            },
            self::API.'/payments/*/verify' => fn (HttpRequest $request) => Http::response([
                'message' => 'ok',
                'errors' => null,
                'data' => [
                    'id' => basename(dirname($request->url())),
                    'status' => $this->statut,
                    'amount' => $this->montant,
                    'currency' => ['code' => $this->devise],
                    'environment' => $this->environnement,
                    'metadata' => ['manoir_payment' => $this->reference],
                    'capture' => ['method' => ['short_code' => $this->methode]],
                ],
            ], $this->codeLecture),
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
    private function verifier(int $paymentId, array $body = []): TestResponse
    {
        return $this->actingAsJwt($this->client)->postJson("/api/payments/{$paymentId}/verify", $body);
    }

    private function webhook(string $evenement = 'payment.success', string $id = 'py_1', string $secret = 'moneroo_webhook_phpunit'): TestResponse
    {
        $corps = json_encode(['event' => $evenement, 'data' => ['id' => $id, 'status' => 'success', 'amount' => 30000]]);

        return $this->call('POST', '/api/webhooks/moneroo', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_MONEROO_SIGNATURE' => hash_hmac('sha256', $corps, $secret),
        ], $corps);
    }

    public function test_le_serveur_cree_le_paiement_et_ne_donne_que_le_lien_de_la_page(): void
    {
        $this->fakeMoneroo();

        $response = $this->preparer()
            ->assertCreated()
            ->assertJsonPath('moneroo', ['payment_url' => 'https://checkout.moneroo.io/py_1'])
            ->assertJsonPath('fedapay', null)
            ->assertJsonPath('payment.provider', 'moneroo');

        $this->assertStringNotContainsString('moneroo_phpunit', $response->getContent());

        $payment = Payment::sole();
        $this->assertSame('py_1', $payment->provider_reference);
        Http::assertSent(fn (HttpRequest $request) => $request->url() === self::API.'/payments/initialize'
            && $request->header('Authorization')[0] === 'Bearer moneroo_phpunit'
            && $request['amount'] === 30000
            && $request['currency'] === 'XOF'
            && $request['return_url'] === "https://lemanoir.bj/espace-client/reservations?reservation={$this->reservation->id}&payment={$payment->id}"
            && $request['metadata'] === ['manoir_payment' => $payment->transaction_id]
            && $request['customer'] === [
                'email' => 'awa@example.com',
                'first_name' => 'Awa',
                'last_name' => 'Kone Diallo',
                'phone' => '+2290197000000',
            ]);
    }

    public function test_un_paiement_reussi_chez_moneroo_confirme_le_sejour(): void
    {
        $this->fakeMoneroo();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'success';

        $this->verifier($paymentId)
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('payment.channel', 'mtn')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame('py_1', StayVoucher::sole()->transaction_reference);
    }

    public function test_un_succes_annonce_par_le_navigateur_ne_suffit_jamais(): void
    {
        $this->fakeMoneroo();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'pending';

        $this->verifier($paymentId, ['transaction_id' => 'py_autre', 'outcome' => 'success'])
            ->assertOk()
            ->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_apres_un_refus_chez_moneroo_un_nouveau_paiement_est_ouvert(): void
    {
        $this->fakeMoneroo();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'failed';

        $this->verifier($paymentId)
            ->assertJsonPath('payment.status', 'failed')
            ->assertJsonPath('reservation_status', 'VALIDEE_PAIEMENT_REQUIS');

        $this->statut = 'initiated';
        $nouveau = $this->preparer()
            ->assertCreated()
            ->assertJsonPath('moneroo.payment_url', 'https://checkout.moneroo.io/py_2')
            ->json('payment.id');
        $this->assertNotSame($paymentId, $nouveau);

        $this->statut = 'success';
        $this->verifier($nouveau)->assertJsonPath('payment.status', 'success');
    }

    public function test_annuler_sur_la_page_moneroo_laisse_le_paiement_en_attente(): void
    {
        $this->fakeMoneroo();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'cancelled';

        // Rien n'a ete soumis a l'operateur : ce n'est pas un echec.
        $this->verifier($paymentId, ['outcome' => 'failed'])
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('reservation_status', 'VALIDEE_PAIEMENT_REQUIS');

        // Reprise : meme paiement, nouvelle page Moneroo (l'ancienne est close).
        $this->statut = 'initiated';
        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('payment.status', 'pending')
            ->assertJsonPath('moneroo.payment_url', 'https://checkout.moneroo.io/py_2');

        $this->statut = 'success';
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'success');
        $this->assertSame(1, Payment::count());
    }

    public function test_un_paiement_quitte_puis_repris_garde_la_meme_page(): void
    {
        $this->fakeMoneroo();
        $paymentId = $this->preparer()->json('payment.id');

        // Le client revient sans avoir paye : toujours en attente, et payable.
        $this->verifier($paymentId, ['outcome' => 'failed'])->assertJsonPath('payment.status', 'pending');

        $this->travel(5)->hours();
        $this->preparer()
            ->assertJsonPath('payment.id', $paymentId)
            ->assertJsonPath('moneroo.payment_url', 'https://checkout.moneroo.io/py_1');
        $this->assertSame(1, $this->creations);

        // Connexion perdue pendant le paiement : seul le webhook l'annonce.
        $this->statut = 'success';
        $this->webhook()->assertOk()->assertJsonPath('ignored', false);
        $this->webhook()->assertOk();

        $this->assertSame(Payment::STATUS_SUCCESS, Payment::sole()->status);
        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame(1, StayVoucher::count());
    }

    public function test_un_autre_montant_une_autre_devise_ou_une_autre_reference_ne_valide_rien(): void
    {
        $this->fakeMoneroo();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'success';

        $this->devise = 'USD';
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');
        $this->devise = 'XOF';

        $this->montant = 100;
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');
        $this->montant = 30000;

        $this->reference = 'MANOIR999AUTRE';
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_paiement_d_essai_ne_regle_pas_un_sejour_en_production(): void
    {
        $this->environnement = 'production';
        config(['moneroo.sandbox' => false]);
        $this->fakeMoneroo();
        $paymentId = $this->preparer()->assertCreated()->json('payment.id');
        $this->statut = 'success';

        $this->environnement = 'sandbox';
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'pending');

        $this->environnement = 'production';
        $this->verifier($paymentId)->assertJsonPath('payment.status', 'success');
    }

    #[DataProvider('environnementsMelanges')]
    public function test_une_cle_du_mauvais_environnement_ferme_le_paiement(bool $sandbox, string $environnement): void
    {
        config(['moneroo.sandbox' => $sandbox]);
        $this->environnement = $environnement;
        $this->fakeMoneroo();

        $this->preparer()->assertStatus(503)->assertJsonMissingPath('moneroo');

        $this->assertNull(Payment::sole()->provider_reference);
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function environnementsMelanges(): array
    {
        return [
            'cle reelle en test' => [true, 'production'],
            'cle de test en production' => [false, 'sandbox'],
        ];
    }

    public function test_la_passerelle_de_test_en_dollars_confirme_un_paiement_en_sandbox(): void
    {
        config(['moneroo.currency' => 'USD']);
        $this->devise = 'USD';
        $this->methode = 'moneroo_payment_demo';
        $this->fakeMoneroo();
        $paymentId = $this->preparer()->json('payment.id');
        $this->statut = 'success';

        $this->verifier($paymentId)
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('payment.channel', 'moneroo_test');

        Http::assertSent(fn (HttpRequest $request) => $request->method() === 'POST' && $request['currency'] === 'USD');
    }

    public function test_un_numero_refuse_par_moneroo_n_empeche_pas_de_payer(): void
    {
        $this->telephoneRefuse = true;
        $this->fakeMoneroo();

        $this->preparer()->assertCreated()->assertJsonPath('moneroo.payment_url', 'https://checkout.moneroo.io/py_1');
    }

    public function test_un_lien_hors_de_moneroo_est_refuse(): void
    {
        $this->fakeMoneroo();

        foreach (['https://moneroo.io.pirate.example/py', 'http://checkout.moneroo.io/py'] as $this->lien) {
            $this->preparer()->assertStatus(502)->assertJsonMissingPath('moneroo');
        }

        $this->assertNull(Payment::sole()->provider_reference);
    }

    #[DataProvider('reponsesInutilisables')]
    public function test_moneroo_indisponible_ou_cle_refusee_n_ouvre_rien(int $code): void
    {
        Http::fake([self::API.'/*' => Http::response(['message' => 'Erreur', 'data' => null], $code)]);

        $this->preparer()->assertStatus(502)->assertJsonMissingPath('moneroo');

        $this->assertNull(Payment::sole()->provider_reference);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function reponsesInutilisables(): array
    {
        return ['panne' => [503], 'cle refusee' => [401]];
    }

    public function test_sans_cle_le_paiement_en_ligne_est_ferme(): void
    {
        config(['moneroo.secret_key' => '']);
        Http::fake();

        $this->preparer()->assertStatus(503);

        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }

    public function test_le_webhook_ne_croit_pas_son_contenu_mais_moneroo(): void
    {
        $this->fakeMoneroo();
        $this->preparer();

        $this->webhook()->assertOk();

        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);
    }

    public function test_un_webhook_mal_signe_est_refuse(): void
    {
        $this->fakeMoneroo();
        $this->preparer();
        $this->statut = 'success';

        $this->webhook(secret: 'mauvais')->assertForbidden();
        $this->postJson('/api/webhooks/moneroo', ['event' => 'payment.success', 'data' => ['id' => 'py_1']])->assertForbidden();

        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);
    }

    public function test_sans_secret_le_webhook_est_ferme(): void
    {
        config(['moneroo.webhook_secret' => null]);

        $this->webhook(secret: '')->assertStatus(503);
    }

    public function test_le_webhook_demande_un_nouvel_envoi_si_le_statut_est_illisible(): void
    {
        $this->fakeMoneroo();
        $this->preparer();

        foreach ([500, 429, 401] as $this->codeLecture) {
            $this->webhook()->assertStatus(503);
        }
    }

    public function test_le_webhook_ignore_ce_qui_ne_concerne_pas_le_site(): void
    {
        Http::fake();

        $this->webhook(id: 'py_inconnu')->assertOk()->assertJsonPath('ignored', true);
        $this->webhook('payout.success')->assertOk()->assertJsonPath('ignored', true);
        $this->webhook('payment.initiated')->assertOk()->assertJsonPath('ignored', true);

        Http::assertNothingSent();
    }
}
