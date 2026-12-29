<?php

namespace Tests\Unit\Services;

use App\Models\Payment;
use App\Services\PaymentRelays\FeexPayPaymentRelay;
use App\Services\Payments\PaymentException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Fixtures\UnsavedPayment;
use Tests\TestCase;

/** API FeexPay simulee : la cle reste sur le serveur, qui impose le paiement. */
class FeexPayPaymentRelayTest extends TestCase
{
    use UnsavedPayment;

    private const API = 'https://api-v2.feexpay.me/api/transactions';

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        config([
            'feexpay.base_url' => 'https://api-v2.feexpay.me',
            'feexpay.api_key' => 'fp_cle_phpunit',
            'feexpay.shop_id' => 'shop_phpunit',
            'feexpay.currency' => 'XOF',
        ]);
        Http::preventStrayRequests();
    }

    private function envoye(): Payment
    {
        return $this->payment('feexpay', ['metadata' => ['submitted_at' => now()->toIso8601String()]]);
    }

    /**
     * @param  callable(): mixed  $appel
     */
    private function assertRefuse(int $code, callable $appel): void
    {
        try {
            $appel();
        } catch (PaymentException $exception) {
            $this->assertSame($code, $exception->status);

            return;
        }

        $this->fail('Le relais devait refuser.');
    }

    public function test_le_serveur_ajoute_la_cle_et_impose_montant_devise_et_reference(): void
    {
        Http::fake([self::API.'/requesttopay/integration' => Http::response(['reference' => 'fp-1', 'status' => 'PENDING'])]);

        $reponse = (new FeexPayPaymentRelay)->send($this->envoye(), 'mobile', [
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
        ]);

        $this->assertSame(['status' => 200, 'body' => ['reference' => 'fp-1', 'status' => 'PENDING']], $reponse);
        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer fp_cle_phpunit')
            && $request->data() == [
                'phoneNumber' => '2290197000000',
                'reseau' => 'MTN',
                'otp' => '',
                'amount' => 30000,
                'currency' => 'XOF',
                'shop' => 'shop_phpunit',
                'callback_info' => ['manoir_payment' => 'MANOIR42ABC'],
                'custom_id' => 'MANOIR42ABC',
            ]);
    }

    public function test_une_carte_renvoie_la_page_de_paiement(): void
    {
        Http::fake([self::API.'/public/requesttopay/init' => Http::response(['payment_url' => 'https://carte.feexpay.me/x'])]);

        $this->assertSame('https://carte.feexpay.me/x', (new FeexPayPaymentRelay)->send($this->envoye(), 'card', ['first_name' => 'AWA'])['body']['payment_url']);
    }

    public function test_rien_ne_part_sans_envoi_declare(): void
    {
        Http::fake();

        $this->assertRefuse(422, fn () => (new FeexPayPaymentRelay)->send($this->payment('feexpay'), 'mobile', ['reseau' => 'MTN']));
        Http::assertNothingSent();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function reseauxEnNairas(): array
    {
        return ['virement' => ['BANK TRANSFER NG'], 'banque' => ['PAY WITH BANK NG'], 'ussd' => ['USSD'], 'enaira' => ['ENAIRA']];
    }

    #[DataProvider('reseauxEnNairas')]
    public function test_un_paiement_en_nairas_est_refuse(string $reseau): void
    {
        Http::fake();

        $this->assertRefuse(422, fn () => (new FeexPayPaymentRelay)->send($this->envoye(), 'mobile', ['reseau' => $reseau]));
        Http::assertNothingSent();
    }

    public function test_un_paiement_ne_suit_que_ses_propres_transactions(): void
    {
        Http::fake([
            self::API.'/public/requesttopay/bmo' => Http::response(['reference' => 'bmo-1', 'status' => 'PENDING']),
            self::API.'/public/requesttopay/bmo/confirm' => Http::response(['status' => 'SUCCESSFUL']),
            self::API.'/public/single/status/bmo-1' => Http::response(['status' => 'PENDING']),
        ]);
        $relais = new FeexPayPaymentRelay;
        $payment = $this->envoye();

        $this->assertRefuse(404, fn () => $relais->status($payment, 'bmo-1'));
        $this->assertRefuse(404, fn () => $relais->send($payment, 'bmo-confirm', ['reference' => 'bmo-1', 'otp' => '1234']));

        $relais->send($payment, 'bmo', ['phoneNumber' => '2290197000000']);
        $this->assertSame('PENDING', $relais->status($payment, 'bmo-1')['body']['status']);
        $this->assertRefuse(404, fn () => $relais->status($payment, 'transaction-d-un-autre'));
        $relais->send($payment, 'bmo-confirm', ['reference' => 'bmo-1', 'otp' => '1234']);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/bmo/confirm')
            && $request->data() == ['reference' => 'bmo-1', 'otp' => '1234']);
    }

    public function test_un_refus_de_feexpay_est_rendu_tel_quel_sans_nouvel_essai(): void
    {
        Http::fake([self::API.'/*' => Http::response(['message' => 'Unauthorized'], 401)]);

        $this->assertSame(401, (new FeexPayPaymentRelay)->send($this->envoye(), 'mobile', ['reseau' => 'MTN'])['status']);
        Http::assertSentCount(1);
    }

    public function test_feexpay_injoignable_n_est_jamais_reessaye(): void
    {
        $appels = 0;
        Http::fake(function () use (&$appels): never {
            $appels++;

            throw new ConnectionException('delai depasse');
        });

        $this->assertRefuse(504, fn () => (new FeexPayPaymentRelay)->send($this->envoye(), 'mobile', ['reseau' => 'MTN']));
        $this->assertSame(1, $appels);
    }
}
