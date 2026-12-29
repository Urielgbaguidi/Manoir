<?php

namespace Tests\Unit\Services;

use App\Exceptions\NotificationMustBeSigned;
use App\Services\PaymentProviders\FedaPayPaymentProvider;
use App\Services\Payments\PaymentException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\UnsavedPayment;
use Tests\TestCase;

/** API FedaPay simulee : aucun appel reel. */
class FedaPayPaymentProviderTest extends TestCase
{
    use UnsavedPayment;

    private const API = 'https://sandbox-api.fedapay.com/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.frontend_url' => 'https://lemanoir.bj',
            'fedapay.environment' => 'sandbox',
            'fedapay.checkout_mode' => 'popup',
            'fedapay.base_url' => self::API,
            'fedapay.public_key' => 'pk_sandbox_phpunit',
            'fedapay.secret_key' => 'sk_sandbox_phpunit',
            'fedapay.webhook_secret' => 'secret-webhook',
            'fedapay.webhook_tolerance' => 300,
        ]);
        Http::preventStrayRequests();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function transaction(array $overrides = []): array
    {
        return ['v1/transaction' => [
            'id' => 4242,
            'amount' => 30000,
            'status' => 'approved',
            'mode' => 'mtn_open',
            'merchant_reference' => 'MANOIR42ABC',
            ...$overrides,
        ]];
    }

    public function test_la_transaction_est_ouverte_avec_notre_montant_et_notre_reference(): void
    {
        Http::fake([self::API.'/transactions' => Http::response($this->transaction(['status' => 'pending']), 201)]);

        $this->assertSame('4242', (new FedaPayPaymentProvider)->openTransaction($this->payment('fedapay')));

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer sk_sandbox_phpunit')
            && $request['amount'] === 30000
            && $request['currency'] === ['iso' => 'XOF']
            && $request['merchant_reference'] === 'MANOIR42ABC'
            && ! isset($request['callback_url'])
            && $request['customer'] === [
                'firstname' => 'Awa',
                'lastname' => 'Kone Diallo',
                'email' => 'awa@example.com',
                'phone_number' => ['number' => '0197000000', 'country' => 'bj'],
            ]);
    }

    public function test_un_numero_refuse_n_empeche_pas_de_payer(): void
    {
        Http::fake([self::API.'/transactions' => fn (Request $request) => isset($request['customer']['phone_number'])
            ? Http::response(['message' => 'Numero invalide'], 422)
            : Http::response($this->transaction(['status' => 'pending']), 201)]);

        $this->assertSame('4242', (new FedaPayPaymentProvider)->openTransaction($this->payment('fedapay')));
    }

    public function test_une_transaction_deja_creee_est_retrouvee_par_notre_reference(): void
    {
        Http::fake([
            self::API.'/transactions' => Http::response([], 500),
            self::API.'/transactions/merchant/MANOIR42ABC' => Http::response($this->transaction(['status' => 'pending'])),
        ]);

        $this->assertSame('4242', (new FedaPayPaymentProvider)->openTransaction($this->payment('fedapay')));
    }

    public function test_fedapay_injoignable_n_ouvre_rien(): void
    {
        Http::fake([self::API.'/*' => Http::response([], 503)]);

        $this->expectException(PaymentException::class);

        (new FedaPayPaymentProvider)->openTransaction($this->payment('fedapay'));
    }

    public function test_la_fenetre_ne_recoit_que_la_cle_publique(): void
    {
        $config = (new FedaPayPaymentProvider)->checkoutConfig($this->payment('fedapay', ['provider_reference' => '4242']));

        $this->assertSame(
            ['pk_sandbox_phpunit', 'sandbox', 4242, null],
            [$config['public_key'], $config['environment'], $config['transaction_id'], $config['payment_url']]
        );
        $this->assertStringNotContainsString('sk_', (string) json_encode($config));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function clesPubliquesDouteuses(): array
    {
        return ['cle secrete' => ['sk_sandbox_x'], 'autre environnement' => ['pk_live_x'], 'vide' => ['']];
    }

    #[DataProvider('clesPubliquesDouteuses')]
    public function test_une_cle_qui_n_est_pas_la_publique_ne_part_jamais_au_navigateur(string $cle): void
    {
        config(['fedapay.public_key' => $cle]);

        $this->expectExceptionObject(new PaymentException('Le paiement en ligne n\'est pas encore disponible. Réessayez plus tard.', 503));

        (new FedaPayPaymentProvider)->checkoutConfig($this->payment('fedapay', ['provider_reference' => '4242']));
    }

    public function test_le_mode_page_renvoie_le_lien_de_paiement(): void
    {
        config(['fedapay.checkout_mode' => 'page']);
        Http::fake([
            self::API.'/transactions/4242/token' => Http::response(['url' => 'https://sandbox-process.fedapay.com/abc']),
            self::API.'/transactions' => Http::response($this->transaction(['status' => 'pending']), 201),
        ]);
        $payment = $this->payment('fedapay', ['provider_reference' => '4242']);

        (new FedaPayPaymentProvider)->openTransaction($payment);

        $this->assertSame('https://sandbox-process.fedapay.com/abc', (new FedaPayPaymentProvider)->checkoutConfig($payment)['payment_url']);
        Http::assertSent(fn (Request $request) => ($request['callback_url'] ?? null) === 'https://lemanoir.bj/espace-client/reservations?reservation=42&payment=7');
    }

    /**
     * @return array<string, array{string|null, int}>
     */
    public static function liensDouteux(): array
    {
        return [
            'absent' => [null, 500],
            'autre domaine' => ['https://fedapay.com.pirate.example/abc', 200],
            'sans https' => ['http://sandbox-process.fedapay.com/abc', 200],
        ];
    }

    #[DataProvider('liensDouteux')]
    public function test_un_lien_absent_ou_hors_de_fedapay_est_refuse(?string $lien, int $code): void
    {
        config(['fedapay.checkout_mode' => 'page']);
        Http::fake([self::API.'/transactions/4242/token' => Http::response(['url' => $lien], $code)]);

        $this->expectException(PaymentException::class);

        (new FedaPayPaymentProvider)->checkoutConfig($this->payment('fedapay', ['provider_reference' => '4242']));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function statuts(): array
    {
        return [
            'accepte' => ['approved', 'SUCCESSFUL'],
            'refuse, a retenter' => ['declined', 'DECLINED'],
            // « Annuler » laisse la meme transaction payable.
            'annule' => ['canceled', 'PENDING'],
            'expire' => ['expired', 'FAILED'],
            'en attente' => ['pending', 'PENDING'],
        ];
    }

    #[DataProvider('statuts')]
    public function test_chaque_statut_a_son_equivalent(string $fedapay, string $attendu): void
    {
        Http::fake([self::API.'/transactions/4242' => Http::response($this->transaction(['status' => $fedapay]))]);

        $transaction = (new FedaPayPaymentProvider)->verifyTransaction('4242');

        $this->assertSame(
            [$attendu, 30000, 'mtn', 'MANOIR42ABC'],
            [$transaction->status(), $transaction->amount(), $transaction->channel(), $transaction->paymentReference()]
        );
    }

    public function test_le_moyen_de_paiement_du_sandbox_est_reconnu(): void
    {
        Http::fake([self::API.'/transactions/4242' => Http::response($this->transaction(['mode' => 'momo_test']))]);

        $this->assertSame('momo_test', (new FedaPayPaymentProvider)->verifyTransaction('4242')->channel());
    }

    public function test_une_panne_ne_dit_rien_de_la_transaction(): void
    {
        Http::fake([self::API.'/transactions/4242' => Http::response([], 500)]);

        $this->assertFalse((new FedaPayPaymentProvider)->verifyTransaction('4242')->reachedProvider());
    }

    /**
     * @param  array<string, mixed>  $evenement
     * @return array<string, mixed>|null
     */
    private function lireLEnvoi(array $evenement, string $secret = 'secret-webhook', int $age = 0): ?array
    {
        $corps = (string) json_encode($evenement);
        $horodatage = time() - $age;

        return (new FedaPayPaymentProvider)->readNotification($corps, [
            'x-fedapay-signature' => "t={$horodatage},s=".hash_hmac('sha256', $horodatage.'.'.$corps, $secret),
        ]);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function formesDEvenement(): array
    {
        return [
            'objet' => [['name' => 'transaction.approved', 'entity' => ['id' => 4242]]],
            'json en texte' => [['name' => 'transaction.approved', 'entity' => '{"id":4242}']],
            'identifiant seul' => [['type' => 'transaction.approved', 'object_id' => '4242']],
        ];
    }

    /**
     * @param  array<string, mixed>  $evenement
     */
    #[DataProvider('formesDEvenement')]
    public function test_un_envoi_signe_designe_la_transaction_sans_faire_foi(array $evenement): void
    {
        $notification = $this->lireLEnvoi($evenement);

        $this->assertSame('4242', $notification['transaction']);
        $this->assertNull($notification['status']);
    }

    public function test_un_envoi_sans_rapport_est_ignore(): void
    {
        $this->assertNull($this->lireLEnvoi(['name' => 'customer.created', 'entity' => ['id' => 4242]]));
    }

    /**
     * @return array<string, array{string, string, int}>
     */
    public static function signaturesRefusees(): array
    {
        return [
            'mauvais secret' => ['secret-webhook', 'mauvais', 0],
            'rejoue' => ['secret-webhook', 'secret-webhook', 600],
            'secret vide' => ['', '', 0],
        ];
    }

    #[DataProvider('signaturesRefusees')]
    public function test_un_envoi_mal_signe_ou_rejoue_est_refuse(string $configure, string $utilise, int $age): void
    {
        config(['fedapay.webhook_secret' => $configure]);

        $this->expectException(NotificationMustBeSigned::class);

        $this->lireLEnvoi(['name' => 'transaction.approved', 'entity' => ['id' => 4242]], $utilise, $age);
    }

    /**
     * @return array<string, array{string, string, string, bool}>
     */
    public static function reglages(): array
    {
        return [
            'reel' => ['live', 'pk_live_x', 'sk_live_x', false],
            'sandbox' => ['sandbox', 'pk_sandbox_x', 'sk_sandbox_x', true],
            'cle de test oubliee' => ['live', 'pk_live_x', 'sk_sandbox_x', true],
        ];
    }

    #[DataProvider('reglages')]
    public function test_l_argent_de_test_est_reconnu(string $environnement, string $publique, string $secrete, bool $test): void
    {
        config(['fedapay.environment' => $environnement, 'fedapay.public_key' => $publique, 'fedapay.secret_key' => $secrete]);

        $this->assertSame($test, (new FedaPayPaymentProvider)->usesTestMoney());
    }
}
