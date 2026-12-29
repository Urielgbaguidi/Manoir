<?php

namespace Tests\Unit\Services;

use App\Exceptions\NotificationMustBeReadable;
use App\Exceptions\NotificationMustBeSigned;
use App\Models\Payment;
use App\Services\PaymentProviders\MonerooPaymentProvider;
use App\Services\Payments\PaymentException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\UnsavedPayment;
use Tests\TestCase;

/** API Moneroo simulee : aucun appel reel. */
class MonerooPaymentProviderTest extends TestCase
{
    use UnsavedPayment;

    private const API = 'https://api.moneroo.io/v1';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.frontend_url' => 'https://lemanoir.bj',
            'moneroo.sandbox' => true,
            'moneroo.currency' => 'XOF',
            'moneroo.base_url' => self::API,
            'moneroo.secret_key' => 'cle-secrete',
            'moneroo.webhook_secret' => 'secret-webhook',
        ]);
        Http::preventStrayRequests();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function repondre(array $data = [], int $code = 200, string $lien = 'https://checkout.moneroo.io/py_1'): void
    {
        Http::fake([
            self::API.'/payments/initialize' => fn (Request $request) => Http::response(['data' => ['id' => 'py_1', 'checkout_url' => $lien]], 201),
            self::API.'/payments/py_1/verify' => Http::response(['data' => [
                'id' => 'py_1',
                'status' => 'success',
                'amount' => 30000,
                'currency' => ['code' => 'XOF'],
                'environment' => 'sandbox',
                'metadata' => ['manoir_payment' => 'MANOIR42ABC'],
                'capture' => ['method' => ['short_code' => 'mtn_bj']],
                ...$data,
            ]], $code),
        ]);
    }

    public function test_le_paiement_est_ouvert_avec_notre_montant_et_notre_reference(): void
    {
        $this->repondre();
        $payment = $this->payment('moneroo');
        $moneroo = new MonerooPaymentProvider;

        $this->assertSame('py_1', $moneroo->openTransaction($payment));
        // Le navigateur ne recoit que le lien de la page.
        $this->assertSame(['payment_url' => 'https://checkout.moneroo.io/py_1'], $moneroo->checkoutConfig($payment));

        Http::assertSent(fn (Request $request) => $request->url() === self::API.'/payments/initialize'
            && $request->hasHeader('Authorization', 'Bearer cle-secrete')
            && $request['amount'] === 30000
            && $request['currency'] === 'XOF'
            && $request['return_url'] === 'https://lemanoir.bj/espace-client/reservations?reservation=42&payment=7'
            && $request['metadata'] === ['manoir_payment' => 'MANOIR42ABC']
            && $request['customer'] === [
                'email' => 'awa@example.com',
                'first_name' => 'Awa',
                'last_name' => 'Kone Diallo',
                'phone' => '+2290197000000',
            ]);
    }

    public function test_un_numero_refuse_n_empeche_pas_de_payer(): void
    {
        Http::fake([self::API.'/payments/initialize' => fn (Request $request) => isset($request['customer']['phone'])
            ? Http::response(['message' => 'Invalid phone', 'data' => null], 422)
            : Http::response(['data' => ['id' => 'py_1', 'checkout_url' => 'https://checkout.moneroo.io/py_1']], 201)]);
        $this->repondre();

        $this->assertSame('py_1', (new MonerooPaymentProvider)->openTransaction($this->payment('moneroo')));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function liensDouteux(): array
    {
        return ['autre domaine' => ['https://moneroo.io.pirate.example/py'], 'sans https' => ['http://checkout.moneroo.io/py']];
    }

    #[DataProvider('liensDouteux')]
    public function test_un_lien_hors_de_moneroo_est_refuse(string $lien): void
    {
        $this->repondre(lien: $lien);

        $this->expectExceptionObject(new PaymentException('Le service de paiement ne répond pas. Aucun montant n\'a été débité : réessayez dans un instant.', 502));

        (new MonerooPaymentProvider)->openTransaction($this->payment('moneroo'));
    }

    /**
     * @return array<string, array{int}>
     */
    public static function reponsesInutilisables(): array
    {
        return ['panne' => [503], 'cle refusee' => [401]];
    }

    #[DataProvider('reponsesInutilisables')]
    public function test_moneroo_indisponible_ou_cle_refusee_n_ouvre_rien(int $code): void
    {
        Http::fake([self::API.'/*' => Http::response(['message' => 'Erreur', 'data' => null], $code)]);

        $this->expectException(PaymentException::class);

        (new MonerooPaymentProvider)->openTransaction($this->payment('moneroo'));
    }

    /**
     * @return array<string, array{bool, string}>
     */
    public static function environnementsMelanges(): array
    {
        return ['cle reelle en test' => [true, 'production'], 'cle de test en production' => [false, 'sandbox']];
    }

    #[DataProvider('environnementsMelanges')]
    public function test_une_cle_du_mauvais_environnement_ferme_le_paiement(bool $sandbox, string $environnement): void
    {
        config(['moneroo.sandbox' => $sandbox]);
        $this->repondre(['environment' => $environnement]);

        try {
            (new MonerooPaymentProvider)->openTransaction($this->payment('moneroo'));
            $this->fail('Le paiement devait rester ferme.');
        } catch (PaymentException $exception) {
            $this->assertSame(503, $exception->status);
        }
    }

    public function test_la_transaction_relue_dit_statut_montant_moyen_et_reference(): void
    {
        $this->repondre();

        $transaction = (new MonerooPaymentProvider)->verifyTransaction('py_1');

        $this->assertSame(
            ['SUCCESSFUL', 30000, 'mtn', 'MANOIR42ABC'],
            [$transaction->status(), $transaction->amount(), $transaction->channel(), $transaction->paymentReference()]
        );
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function statuts(): array
    {
        return [
            'rien fait' => ['initiated', 'PENDING'],
            'en attente' => ['pending', 'PENDING'],
            'refuse' => ['failed', 'FAILED'],
            'annule' => ['cancelled', Payment::PROVIDER_ABANDONED],
        ];
    }

    #[DataProvider('statuts')]
    public function test_chaque_statut_a_son_equivalent(string $moneroo, string $attendu): void
    {
        $this->repondre(['status' => $moneroo]);

        $this->assertSame($attendu, (new MonerooPaymentProvider)->verifyTransaction('py_1')->status());
    }

    public function test_une_autre_devise_n_a_pas_de_montant(): void
    {
        $this->repondre(['currency' => ['code' => 'USD']]);

        $this->assertNull((new MonerooPaymentProvider)->verifyTransaction('py_1')->amount());
    }

    public function test_la_passerelle_de_test_en_dollars_est_reconnue(): void
    {
        config(['moneroo.currency' => 'USD']);
        $this->repondre(['currency' => ['code' => 'USD'], 'capture' => ['method' => ['short_code' => 'moneroo_payment_demo']]]);

        $transaction = (new MonerooPaymentProvider)->verifyTransaction('py_1');

        $this->assertSame([30000, 'moneroo_test'], [$transaction->amount(), $transaction->channel()]);
    }

    public function test_un_paiement_d_essai_ne_vaut_rien_en_mode_reel(): void
    {
        config(['moneroo.sandbox' => false]);
        $this->repondre(['environment' => 'sandbox']);

        $this->assertSame('PENDING', (new MonerooPaymentProvider)->verifyTransaction('py_1')->status());
    }

    /**
     * @return array<string, array{int}>
     */
    public static function lecturesImpossibles(): array
    {
        return ['panne' => [500], 'trop d\'appels' => [429], 'cle refusee' => [401]];
    }

    #[DataProvider('lecturesImpossibles')]
    public function test_une_lecture_impossible_ne_dit_rien_du_paiement(int $code): void
    {
        $this->repondre(code: $code);

        $this->assertFalse((new MonerooPaymentProvider)->verifyTransaction('py_1')->reachedProvider());
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lireLEnvoi(string $corps, string $secret = 'secret-webhook'): ?array
    {
        return (new MonerooPaymentProvider)->readNotification($corps, ['x-moneroo-signature' => hash_hmac('sha256', $corps, $secret)]);
    }

    private function evenement(string $nom): string
    {
        return (string) json_encode(['event' => $nom, 'data' => ['id' => 'py_1', 'status' => 'success', 'amount' => 30000]]);
    }

    public function test_un_envoi_signe_designe_la_transaction_sans_faire_foi(): void
    {
        $notification = $this->lireLEnvoi($this->evenement('payment.success'));

        $this->assertSame('py_1', $notification['transaction']);
        $this->assertNull($notification['status']);
    }

    public function test_un_envoi_sans_rapport_est_ignore(): void
    {
        $this->assertNull($this->lireLEnvoi($this->evenement('payout.success')));
        $this->assertNull($this->lireLEnvoi($this->evenement('payment.initiated')));
    }

    public function test_un_envoi_mal_signe_est_refuse(): void
    {
        $this->expectException(NotificationMustBeSigned::class);

        $this->lireLEnvoi($this->evenement('payment.success'), 'mauvais');
    }

    public function test_un_secret_vide_ne_signe_rien(): void
    {
        config(['moneroo.webhook_secret' => '']);

        $this->expectException(NotificationMustBeSigned::class);

        $this->lireLEnvoi($this->evenement('payment.success'), '');
    }

    public function test_un_envoi_illisible_est_refuse(): void
    {
        $this->expectException(NotificationMustBeReadable::class);

        $this->lireLEnvoi('pas du json');
    }

    public function test_le_sandbox_est_de_l_argent_de_test(): void
    {
        $this->assertTrue((new MonerooPaymentProvider)->usesTestMoney());

        config(['moneroo.sandbox' => false]);
        $this->assertFalse((new MonerooPaymentProvider)->usesTestMoney());
    }
}
