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
use Tests\TestCase;

/**
 * Paiement KkiaPay : transaction creee par le widget dans le navigateur, puis
 * toujours relue par le serveur chez KkiaPay.
 *
 * Toutes les reponses KkiaPay sont simulees : aucun appel reel n'est emis.
 */
class KkiapayPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const STATUS_URL = 'https://api-sandbox.kkiapay.me/api/v1/transactions/status';

    private User $client;

    private Reservation $reservation;

    /** @var array<string, array<string, mixed>> transactions connues de KkiaPay */
    private array $transactions = [];

    private int $codeHttp = 200;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'payments.provider' => 'kkiapay',
            'kkiapay.sandbox' => true,
            'kkiapay.base_url' => 'https://api-sandbox.kkiapay.me',
            'kkiapay.public_key' => 'public_phpunit',
            'kkiapay.private_key' => 'tpk_phpunit',
            'kkiapay.secret' => 'tsk_phpunit',
            'kkiapay.webhook_secret' => 'kkia_webhook_phpunit',
        ]);
        Http::preventStrayRequests();
        Http::fake([self::STATUS_URL => function (HttpRequest $request) {
            if ($this->codeHttp !== 200) {
                return Http::response(['status' => 4003, 'reason' => 'Invalid API KEY'], $this->codeHttp);
            }

            return isset($this->transactions[$request['transactionId']])
                ? Http::response($this->transactions[$request['transactionId']])
                : Http::response(['status' => 'TRANSACTION_NOT_FOUND'], 404);
        }]);
        Mail::fake();

        $room = Room::where('apartment_number', 1)->firstOrFail();
        $this->client = User::factory()->create([
            'name' => 'Awa Kone',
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

    /** Le client a lance une transaction dans le widget. */
    private function transaction(string $id, string $statut, int $montant = 30000, ?string $reference = null): void
    {
        $this->transactions[$id] = [
            'type' => 'DEBIT',
            'status' => $statut,
            'source' => 'MOBILE_MONEY',
            'source_common_name' => 'mtn-benin',
            'amount' => $montant,
            'fees' => 570,
            'state' => null,
            'partnerId' => $reference ?? Payment::latest('id')->firstOrFail()->transaction_id.'-abc123',
            'transactionId' => $id,
        ];
    }

    private function preparer(): TestResponse
    {
        return $this->actingAsJwt($this->client)
            ->withIdempotencyKey()
            ->postJson("/api/reservations/{$this->reservation->id}/payments");
    }

    private function verifier(int $paymentId, ?string $transactionId = null): TestResponse
    {
        return $this->actingAsJwt($this->client)
            ->postJson("/api/payments/{$paymentId}/verify", $transactionId ? ['transaction_id' => $transactionId] : []);
    }

    private function webhook(string $id, ?string $secret = 'kkia_webhook_phpunit', bool $succes = true): TestResponse
    {
        return $this->postJson('/api/webhooks/kkiapay', [
            'transactionId' => $id,
            'isPaymentSucces' => $succes,
            'amount' => 30000,
            'partnerId' => $this->transactions[$id]['partnerId'] ?? null,
            'event' => $succes ? 'transaction.success' : 'transaction.failed',
        ], $secret === null ? [] : ['x-kkiapay-secret' => $secret]);
    }

    public function test_la_fenetre_est_preremplie_et_ne_recoit_que_la_cle_publique(): void
    {
        $response = $this->preparer()
            ->assertCreated()
            ->assertJsonPath('kkiapay.public_key', 'public_phpunit')
            ->assertJsonPath('kkiapay.sandbox', true)
            ->assertJsonPath('kkiapay.amount', 30000)
            ->assertJsonPath('kkiapay.customer', ['name' => 'Awa Kone', 'email' => 'awa@example.com', 'phone' => '0197000000'])
            ->assertJsonPath('fedapay', null)
            ->assertJsonPath('feexpay', null);

        $this->assertStringStartsWith(Payment::sole()->transaction_id.'-', $response->json('kkiapay.reference'));
        $this->assertStringNotContainsString('tpk_phpunit', $response->getContent());
        $this->assertStringNotContainsString('tsk_phpunit', $response->getContent());
    }

    public function test_un_paiement_confirme_par_kkiapay_valide_le_sejour(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('abc123', 'SUCCESS');

        $this->verifier($paymentId, 'abc123')
            ->assertOk()
            ->assertJsonPath('payment.status', 'success')
            ->assertJsonPath('payment.channel', 'mtn')
            ->assertJsonPath('reservation_status', 'SEJOUR_PAYE');

        $this->assertSame('abc123', StayVoucher::sole()->transaction_reference);
        Http::assertSent(fn (HttpRequest $request) => $request->header('X-API-KEY')[0] === 'public_phpunit'
            && $request->header('X-PRIVATE-KEY')[0] === 'tpk_phpunit'
            && $request->header('X-SECRET-KEY')[0] === 'tsk_phpunit');
    }

    public function test_en_production_une_transaction_de_test_ne_valide_aucun_sejour(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('abc123', 'SUCCESS');
        $this->app['env'] = 'production';

        $this->verifier($paymentId, 'abc123')->assertStatus(503);
        $this->webhook('abc123');

        $this->assertSame('pending', Payment::sole()->status);
        $this->assertSame(0, StayVoucher::count());
    }

    public function test_une_transaction_inventee_trop_faible_ou_d_un_autre_paiement_ne_valide_rien(): void
    {
        $paymentId = $this->preparer()->json('payment.id');

        $this->verifier($paymentId, 'inventee')->assertJsonPath('payment.status', 'pending');

        $this->transaction('autre', 'SUCCESS', reference: 'MANOIR999AUTRE');
        $this->verifier($paymentId, 'autre')->assertStatus(422);

        $this->transaction('faible', 'SUCCESS', 100);
        $this->verifier($paymentId, 'faible')->assertJsonPath('payment.status', 'pending');

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_une_transaction_ne_peut_pas_regler_deux_paiements(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('abc123', 'SUCCESS');
        // KkiaPay ne renvoie pas toujours la reference : l'unicite protege seule.
        $this->transactions['abc123']['partnerId'] = null;
        $this->verifier($paymentId, 'abc123')->assertJsonPath('payment.status', 'success');

        $autre = $this->reservation->replicate()->fill([
            'check_in' => now()->addDays(30)->toDateString(),
            'check_out' => now()->addDays(32)->toDateString(),
            'status' => 'VALIDEE_PAIEMENT_REQUIS',
            'payment_deadline' => now()->addHours(12),
        ]);
        $autre->save();
        $this->reservation = $autre;

        $this->verifier($this->preparer()->json('payment.id'), 'abc123')->assertStatus(409);
        $this->assertSame(1, StayVoucher::count());
    }

    public function test_un_echec_puis_un_succes_dans_la_meme_fenetre_valide_le_paiement(): void
    {
        $paymentId = $this->preparer()->json('payment.id');
        $this->transaction('essai1', 'FAILED');
        $this->verifier($paymentId, 'essai1')
            ->assertJsonPath('payment.status', 'failed')
            ->assertJsonPath('payment.provider_status', 'DECLINED');

        $this->transaction('essai2', 'SUCCESS');
        $this->verifier($paymentId, 'essai2')->assertJsonPath('payment.status', 'success');

        $this->assertSame('essai2', Payment::sole()->provider_reference);
    }

    public function test_apres_un_echec_le_meme_paiement_est_repropose(): void
    {
        $premier = $this->preparer();
        $paymentId = $premier->json('payment.id');
        $this->transaction('essai1', 'FAILED');
        $this->verifier($paymentId, 'essai1');

        $second = $this->preparer()->assertCreated()->assertJsonPath('payment.id', $paymentId);

        // KkiaPay refuse une reference deja utilisee : elle change a chaque essai.
        $this->assertNotSame($premier->json('kkiapay.reference'), $second->json('kkiapay.reference'));
    }

    public function test_le_webhook_confirme_meme_si_le_client_n_est_jamais_revenu(): void
    {
        $this->preparer();
        $this->transaction('abc123', 'SUCCESS');

        $this->webhook('abc123')->assertOk()->assertJsonPath('ignored', false);
        $this->webhook('abc123')->assertOk();

        $this->assertSame('SEJOUR_PAYE', $this->reservation->fresh()->status);
        $this->assertSame(1, StayVoucher::count());
    }

    public function test_un_webhook_d_echec_ne_bloque_pas_le_second_essai(): void
    {
        $this->preparer();
        $this->transaction('essai1', 'FAILED');
        $this->webhook('essai1', succes: false)->assertOk();
        $this->assertSame(Payment::STATUS_FAILED, Payment::sole()->status);

        $this->transaction('essai2', 'SUCCESS');
        $this->webhook('essai2')->assertOk();
        $this->assertSame(Payment::STATUS_SUCCESS, Payment::sole()->status);
    }

    public function test_le_webhook_ne_croit_que_kkiapay(): void
    {
        $this->preparer();

        // Le corps annonce un succes, KkiaPay dit « en attente ».
        $this->transaction('abc123', 'PENDING');
        $this->webhook('abc123')->assertOk();
        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);

        // Transaction inconnue de KkiaPay.
        $this->postJson('/api/webhooks/kkiapay', [
            'transactionId' => 'inventee',
            'isPaymentSucces' => true,
            'partnerId' => Payment::sole()->transaction_id,
        ], ['x-kkiapay-secret' => 'kkia_webhook_phpunit'])->assertOk();

        $this->assertSame(0, StayVoucher::count());
    }

    public function test_un_webhook_sans_le_bon_secret_est_refuse(): void
    {
        $this->preparer();
        $this->transaction('abc123', 'SUCCESS');

        $this->webhook('abc123', null)->assertStatus(401);
        $this->webhook('abc123', 'mauvais')->assertStatus(401);

        config(['kkiapay.webhook_secret' => '']);
        $this->webhook('abc123', '')->assertStatus(503);

        $this->assertSame(Payment::STATUS_PENDING, Payment::sole()->status);
    }

    public function test_des_cles_refusees_ou_une_panne_font_renvoyer_le_webhook(): void
    {
        $this->preparer();
        $this->transaction('abc123', 'SUCCESS');

        foreach ([401, 500] as $this->codeHttp) {
            $this->webhook('abc123')->assertStatus(503);
        }
    }

    public function test_la_cle_publique_suffit_en_sandbox_mais_pas_en_live(): void
    {
        config(['kkiapay.private_key' => null, 'kkiapay.secret' => null]);

        config(['kkiapay.sandbox' => false]);
        $this->preparer()->assertStatus(503);

        config(['kkiapay.sandbox' => true]);
        $paymentId = $this->preparer()->assertCreated()->json('payment.id');
        $this->transaction('abc123', 'SUCCESS');
        $this->verifier($paymentId, 'abc123')->assertJsonPath('payment.status', 'success');

        Http::assertSent(fn (HttpRequest $request) => $request->hasHeader('X-API-KEY', 'public_phpunit')
            && ! $request->hasHeader('X-PRIVATE-KEY')
            && ! $request->hasHeader('X-SECRET-KEY'));
    }

    public function test_des_cles_absentes_ou_inversees_ferment_le_paiement(): void
    {
        foreach ([
            ['', 'tpk_x', 'tsk_x'],
            ['tpk_x', 'public', 'tsk_x'],
            ['sk_x', 'pk_x', 'public'],
        ] as [$publique, $privee, $secrete]) {
            config(['kkiapay.public_key' => $publique, 'kkiapay.private_key' => $privee, 'kkiapay.secret' => $secrete]);

            $this->preparer()->assertStatus(503)->assertJsonMissingPath('kkiapay');
        }

        $this->assertSame(0, Payment::count());
        Http::assertNothingSent();
    }
}
