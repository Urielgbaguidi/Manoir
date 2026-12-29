<?php

namespace Tests\Unit\Services;

use App\Exceptions\NotificationMustBeSigned;
use App\Services\PaymentProviders\KkiapayPaymentProvider;
use App\Services\Payments\PaymentException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\UnsavedPayment;
use Tests\TestCase;

/** API KkiaPay simulee : aucun appel reel. */
class KkiapayPaymentProviderTest extends TestCase
{
    use UnsavedPayment;

    private const STATUS_URL = 'https://api-sandbox.kkiapay.me/api/v1/transactions/status';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'kkiapay.sandbox' => true,
            'kkiapay.base_url' => 'https://api-sandbox.kkiapay.me',
            'kkiapay.public_key' => 'public_phpunit',
            'kkiapay.private_key' => 'tpk_phpunit',
            'kkiapay.secret' => 'tsk_phpunit',
            'kkiapay.webhook_secret' => 'secret-webhook',
        ]);
        Http::preventStrayRequests();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function repondre(array $overrides = [], int $code = 200): void
    {
        Http::fake([self::STATUS_URL => Http::response([
            'status' => 'SUCCESS',
            'source' => 'MOBILE_MONEY',
            'source_common_name' => 'mtn-benin',
            'amount' => 30000,
            'partnerId' => 'MANOIR42ABC-abc123',
            'transactionId' => 'tx1',
            ...$overrides,
        ], $code)]);
    }

    public function test_la_fenetre_est_preremplie_et_ne_recoit_que_la_cle_publique(): void
    {
        $kkiapay = new KkiapayPaymentProvider;
        $config = $kkiapay->checkoutConfig($this->payment('kkiapay'));

        $this->assertSame('public_phpunit', $config['public_key']);
        $this->assertSame(30000, $config['amount']);
        $this->assertSame(['name' => 'Awa Kone Diallo', 'email' => 'awa@example.com', 'phone' => '0197000000'], $config['customer']);
        $this->assertDoesNotMatchRegularExpression('/t[ps]k_/', (string) json_encode($config));

        // KkiaPay refuse une reference deja utilisee : elle change a chaque ouverture.
        $this->assertStringStartsWith('MANOIR42ABC-', $config['reference']);
        $this->assertNotSame($config['reference'], $kkiapay->checkoutConfig($this->payment('kkiapay'))['reference']);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function clesInversees(): array
    {
        return [
            'cle privee' => ['tpk_x', 'public', 'tsk_x'],
            'secret' => ['sk_x', 'pk_x', 'public'],
            'meme valeur que le secret' => ['valeur', 'pk_x', 'valeur'],
        ];
    }

    #[DataProvider('clesInversees')]
    public function test_une_cle_privee_ne_part_jamais_au_navigateur(string $publique, string $privee, string $secrete): void
    {
        config(['kkiapay.public_key' => $publique, 'kkiapay.private_key' => $privee, 'kkiapay.secret' => $secrete]);

        $this->expectException(PaymentException::class);

        (new KkiapayPaymentProvider)->checkoutConfig($this->payment('kkiapay'));
    }

    public function test_la_transaction_est_relue_avec_les_cles_du_serveur(): void
    {
        $this->repondre();

        $transaction = (new KkiapayPaymentProvider)->verifyTransaction('tx1');

        $this->assertSame(
            ['SUCCESSFUL', 30000, 'mtn', 'MANOIR42ABC'],
            [$transaction->status(), $transaction->amount(), $transaction->channel(), $transaction->paymentReference()]
        );
        Http::assertSent(fn (Request $request) => $request['transactionId'] === 'tx1'
            && $request->hasHeader('X-API-KEY', 'public_phpunit')
            && $request->hasHeader('X-PRIVATE-KEY', 'tpk_phpunit')
            && $request->hasHeader('X-SECRET-KEY', 'tsk_phpunit'));
    }

    public function test_la_cle_publique_suffit_en_sandbox(): void
    {
        config(['kkiapay.private_key' => null, 'kkiapay.secret' => null]);
        $this->repondre();

        $this->assertTrue((new KkiapayPaymentProvider)->verifyTransaction('tx1')->found());
        Http::assertSent(fn (Request $request) => ! $request->hasHeader('X-PRIVATE-KEY') && ! $request->hasHeader('X-SECRET-KEY'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function statuts(): array
    {
        return [
            'refuse, a retenter' => ['FAILED', 'DECLINED'],
            'solde insuffisant' => ['INSUFFICIENT_FUND', 'DECLINED'],
            'rembourse' => ['REVERTED', 'FAILED'],
            'en attente' => ['PENDING', 'PENDING'],
        ];
    }

    #[DataProvider('statuts')]
    public function test_chaque_statut_a_son_equivalent(string $kkiapay, string $attendu): void
    {
        $this->repondre(['status' => $kkiapay]);

        $this->assertSame($attendu, (new KkiapayPaymentProvider)->verifyTransaction('tx1')->status());
    }

    public function test_une_transaction_inconnue_se_distingue_d_une_panne(): void
    {
        $this->repondre(['status' => 'TRANSACTION_NOT_FOUND'], 404);

        $transaction = (new KkiapayPaymentProvider)->verifyTransaction('tx1');

        $this->assertTrue($transaction->reachedProvider());
        $this->assertFalse($transaction->found());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function lecturesImpossibles(): array
    {
        return ['cles refusees' => [401], 'panne' => [500]];
    }

    #[DataProvider('lecturesImpossibles')]
    public function test_des_cles_refusees_ou_une_panne_ne_disent_rien(int $code): void
    {
        $this->repondre(code: $code);

        $this->assertFalse((new KkiapayPaymentProvider)->verifyTransaction('tx1')->reachedProvider());
    }

    public function test_un_envoi_designe_la_transaction_et_notre_reference_sans_faire_foi(): void
    {
        $notification = (new KkiapayPaymentProvider)->readNotification(
            '{"transactionId":"tx1","isPaymentSucces":true,"amount":30000,"partnerId":"MANOIR42ABC-abc123"}',
            ['x-kkiapay-secret' => 'secret-webhook']
        );

        $this->assertSame(['tx1', ['MANOIR42ABC'], null], [$notification['transaction'], $notification['payment_references'], $notification['status']]);
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function secretsRefuses(): array
    {
        return [
            'absent' => ['secret-webhook', []],
            'mauvais' => ['secret-webhook', ['x-kkiapay-secret' => 'mauvais']],
            'vide des deux cotes' => ['', ['x-kkiapay-secret' => '']],
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    #[DataProvider('secretsRefuses')]
    public function test_un_envoi_sans_le_bon_secret_est_refuse(string $configure, array $headers): void
    {
        config(['kkiapay.webhook_secret' => $configure]);

        $this->expectException(NotificationMustBeSigned::class);

        (new KkiapayPaymentProvider)->readNotification('{"transactionId":"tx1"}', $headers);
    }

    public function test_l_argent_de_test_est_reconnu(): void
    {
        $this->assertTrue((new KkiapayPaymentProvider)->usesTestMoney());

        config(['kkiapay.sandbox' => false]);
        $this->assertTrue((new KkiapayPaymentProvider)->usesTestMoney(), 'Cle de test oubliee.');

        config(['kkiapay.private_key' => 'pk_x', 'kkiapay.secret' => 'sk_x']);
        $this->assertFalse((new KkiapayPaymentProvider)->usesTestMoney());
    }
}
