<?php

namespace Tests\Unit\Services;

use App\Exceptions\NotificationMustBeReadable;
use App\Exceptions\NotificationMustBeSigned;
use App\Services\PaymentProviders\FeexPayPaymentProvider;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\UnsavedPayment;
use Tests\TestCase;

/** API FeexPay simulee : aucun appel reel. */
class FeexPayPaymentProviderTest extends TestCase
{
    use UnsavedPayment;

    private const STATUS_URL = 'https://api-v2.feexpay.me/api/transactions/public/single/status/fp-1';

    private const SECRET = 'fxp_whsec_phpunit';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'feexpay.mode' => 'LIVE',
            'feexpay.base_url' => 'https://api-v2.feexpay.me',
            'feexpay.sdk_url' => 'https://api-v2.feexpay.me/feexpay-javascript-sdk/index.js',
            'feexpay.api_key' => 'fp_cle_phpunit',
            'feexpay.shop_id' => 'shop_phpunit',
            'feexpay.retries' => 0,
            'feexpay.webhook_secret' => self::SECRET,
            'feexpay.webhook_tolerance' => 300,
        ]);
        Http::preventStrayRequests();
    }

    public function test_la_fenetre_est_preremplie_et_ne_recoit_jamais_la_cle(): void
    {
        $config = (new FeexPayPaymentProvider)->checkoutConfig($this->payment('feexpay'));

        $this->assertSame('https://api-v2.feexpay.me/feexpay-javascript-sdk/index.js', $config['sdk_url']);
        $this->assertSame(['fp_relais_manoir', 'shop_phpunit', 'LIVE', 30000], [$config['token'], $config['shop_id'], $config['mode'], $config['amount']]);
        $this->assertSame(['first_name' => 'Awa', 'last_name' => 'Kone Diallo', 'email' => 'awa@example.com', 'phone' => '0197000000'], $config['customer']);
        $this->assertSame('MANOIR42ABC', $config['custom_id']);
        $this->assertSame(['manoir_payment' => 'MANOIR42ABC'], $config['callback_info']);
        $this->assertLessThanOrEqual(40, mb_strlen($config['description']));
        $this->assertStringNotContainsString('fp_cle_phpunit', (string) json_encode($config));
    }

    public function test_seul_le_sandbox_declare_croit_la_fenetre(): void
    {
        config(['feexpay.api_key' => 'test_oubliee']);
        // Une cle de test oubliee en LIVE est signalee, jamais crue sur parole.
        $this->assertFalse((new FeexPayPaymentProvider)->trustsWidgetResult());
        $this->assertTrue((new FeexPayPaymentProvider)->usesTestMoney());

        config(['feexpay.mode' => 'SANDBOX']);
        $this->assertTrue((new FeexPayPaymentProvider)->trustsWidgetResult());
        $this->assertSame('relais_manoir', (new FeexPayPaymentProvider)->checkoutConfig($this->payment('feexpay'))['token']);

        config(['feexpay.mode' => 'LIVE', 'feexpay.api_key' => 'fp_x']);
        $this->assertFalse((new FeexPayPaymentProvider)->usesTestMoney());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function repondre(array $overrides = []): void
    {
        Http::fake([self::STATUS_URL => Http::response([
            'reference' => 'fp-1',
            'amount' => 30000,
            'status' => 'SUCCESSFUL',
            'callback_info' => ['manoir_payment' => 'MANOIR42ABC'],
            'reason' => '',
            ...$overrides,
        ])]);
    }

    public function test_la_transaction_est_relue_avec_la_cle_du_serveur(): void
    {
        $this->repondre(['reseau' => 'MTN']);

        $transaction = (new FeexPayPaymentProvider)->verifyTransaction('fp-1');

        $this->assertSame(
            ['SUCCESSFUL', 30000, 'mtn', 'MANOIR42ABC'],
            [$transaction->status(), $transaction->amount(), $transaction->channel(), $transaction->paymentReference()]
        );
        Http::assertSent(fn (Request $request) => $request->method() === 'GET' && $request->hasHeader('Authorization', 'Bearer fp_cle_phpunit'));
    }

    public function test_une_carte_est_reconnue_a_sa_description(): void
    {
        $this->repondre(['description' => 'Paiement par carte bancaire VISA']);

        $this->assertSame('card', (new FeexPayPaymentProvider)->verifyTransaction('fp-1')->channel());
    }

    public function test_une_autre_devise_n_a_pas_de_montant(): void
    {
        $this->repondre(['currency' => 'NGN']);

        $this->assertNull((new FeexPayPaymentProvider)->verifyTransaction('fp-1')->amount());
    }

    public function test_feexpay_injoignable_ne_dit_rien_de_la_transaction(): void
    {
        Http::fake([self::STATUS_URL => Http::failedConnection()]);

        $this->assertFalse((new FeexPayPaymentProvider)->verifyTransaction('fp-1')->reachedProvider());
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function corps(array $overrides = []): string
    {
        return (string) json_encode([
            'reference' => 'fp-1',
            'status' => 'SUCCESSFUL',
            'amount' => 30000,
            'callback_info' => json_encode(['manoir_payment' => 'MANOIR42ABC']),
            'reason' => '',
            'description' => 'Paiement par carte bancaire VISA',
            ...$overrides,
        ]);
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>|null
     */
    private function lireLEnvoi(string $corps, array $headers = [], string $secret = self::SECRET, ?int $horodatage = null): ?array
    {
        $horodatage ??= time();

        return (new FeexPayPaymentProvider)->readNotification($corps, [
            'x-feexpay-timestamp' => (string) $horodatage,
            'x-feexpay-delivery-id' => 'envoi-1',
            'x-feexpay-event' => 'transaction.successful',
            'x-feexpay-signature' => 'v1=deadbeef,v1='.hash_hmac('sha256', $horodatage.'.envoi-1.'.$corps, $secret),
            ...$headers,
        ]);
    }

    public function test_la_signature_correspond_au_vecteur_de_test_de_la_documentation(): void
    {
        $this->travelTo('@1762790400');
        config(['feexpay.webhook_secret' => 'fxp_whsec_test_9vQ2kXr7LmN4pT8wZ1yB6cD3fH5jK0sA', 'feexpay.webhook_tolerance' => PHP_INT_MAX]);

        $notification = (new FeexPayPaymentProvider)->readNotification(
            '{"reference":"1e636dff-6b81-499e-bf8b-64b4a07a02a8","status":"SUCCESSFUL","amount":250}',
            [
                'x-feexpay-timestamp' => '1762790400',
                'x-feexpay-delivery-id' => '9b2f6c1e-4d7a-4b8e-a1c3-5e6f7a8b9c0d',
                'x-feexpay-event' => 'transaction.successful',
                'x-feexpay-signature' => 'v1=eea4da5dab69a92b2daf07af713c0a474b7bcc1fdaf5b4bea38ff22b63300664',
            ]
        );

        $this->assertSame(250, $notification['amount']);
    }

    public function test_un_envoi_signe_porte_statut_montant_et_reference(): void
    {
        $this->assertSame([
            'transaction' => 'fp-1',
            'payment_references' => ['MANOIR42ABC'],
            'status' => 'SUCCESSFUL',
            'amount' => 30000,
            'channel' => 'card',
            'failure_message' => null,
            'delivery_id' => 'envoi-1',
        ], $this->lireLEnvoi($this->corps()));
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function formesDeReference(): array
    {
        return [
            'objet' => [['callback_info' => ['manoir_payment' => 'MANOIR42ABC']], ['MANOIR42ABC']],
            'texte simple' => [['callback_info' => 'MANOIR42ABC'], ['MANOIR42ABC']],
            'custom_id' => [['callback_info' => null, 'custom_id' => 'MANOIR42ABC'], ['MANOIR42ABC']],
            'description' => [['callback_info' => null, 'description' => 'Le Manoir MANOIR42ABC'], ['MANOIR42ABC']],
            'aucune' => [['callback_info' => ''], []],
        ];
    }

    /**
     * @param  array<string, mixed>  $champs
     * @param  list<string>  $attendu
     */
    #[DataProvider('formesDeReference')]
    public function test_notre_reference_est_lue_sous_toutes_ses_formes(array $champs, array $attendu): void
    {
        $this->assertSame($attendu, $this->lireLEnvoi($this->corps($champs))['payment_references']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function statuts(): array
    {
        return ['delai depasse' => ['TIMEOUT', 'FAILED'], 'refuse' => ['FAILED', 'FAILED'], 'inconnu' => ['PROCESSING', 'PENDING']];
    }

    #[DataProvider('statuts')]
    public function test_chaque_statut_a_son_equivalent(string $feexpay, string $attendu): void
    {
        $this->assertSame($attendu, $this->lireLEnvoi($this->corps(['status' => $feexpay]))['status']);
    }

    public function test_un_envoi_sans_rapport_est_ignore(): void
    {
        $this->assertNull($this->lireLEnvoi($this->corps(), ['x-feexpay-event' => 'payout.successful']));
    }

    public function test_un_evenement_sandbox_n_est_lu_qu_en_sandbox(): void
    {
        $this->assertNull($this->lireLEnvoi($this->corps(['env' => 'sandbox'])));

        config(['feexpay.mode' => 'SANDBOX']);
        $this->assertNotNull($this->lireLEnvoi($this->corps(['env' => 'sandbox'])));
    }

    public function test_un_envoi_sans_statut_est_illisible(): void
    {
        $this->expectException(NotificationMustBeReadable::class);

        $this->lireLEnvoi($this->corps(['status' => null]));
    }

    public function test_une_mauvaise_signature_est_refusee(): void
    {
        $this->expectException(NotificationMustBeSigned::class);

        $this->lireLEnvoi($this->corps(), secret: 'mauvais');
    }

    public function test_un_envoi_trop_ancien_est_refuse(): void
    {
        $this->expectException(NotificationMustBeSigned::class);

        $this->lireLEnvoi($this->corps(), horodatage: time() - 301);
    }

    public function test_un_secret_vide_ne_signe_rien(): void
    {
        config(['feexpay.webhook_secret' => '']);

        $this->expectException(NotificationMustBeSigned::class);

        $this->lireLEnvoi($this->corps(), secret: '');
    }
}
