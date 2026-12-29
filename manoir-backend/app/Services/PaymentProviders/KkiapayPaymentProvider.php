<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Contracts\Services\PaymentProvider;
use App\Exceptions\NotificationMustBeReadable;
use App\Exceptions\NotificationMustBeSigned;
use App\Models\Payment;
use App\Services\Payments\BeninPhoneNumber;
use App\Services\Payments\PaymentException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * KkiaPay avec son widget JavaScript officiel.
 *
 * 1. le navigateur ouvre le widget avec la cle publique : c'est lui qui cree
 *    la transaction, avec notre reference dans `partnerId` ;
 * 2. il annonce l'identifiant de la transaction au serveur ;
 * 3. POST /api/v1/transactions/status (cles du serveur) : seule source du statut et
 *    du montant, en sandbox comme en live.
 */
final readonly class KkiapayPaymentProvider implements PaymentProvider
{
    public function name(): string
    {
        return 'kkiapay';
    }

    /** Sandbox declare, ou cle de test oubliee en mode reel. */
    public function usesTestMoney(): bool
    {
        return $this->isSandbox()
            || preg_match('/^t[ps]k_/i', (string) config('kkiapay.private_key')) === 1
            || preg_match('/^t[ps]k_/i', (string) config('kkiapay.secret')) === 1;
    }

    /** Le sandbox KkiaPay a de vraies transactions de test : tout est verifie. */
    public function trustsWidgetResult(): bool
    {
        return false;
    }

    /** Le widget cree lui-meme la transaction, dans le navigateur. */
    public function opensTransactionServerSide(): bool
    {
        return false;
    }

    /** `partnerId` manque parfois : l'unicite de la transaction protege seule. */
    public function alwaysReturnsPaymentReference(): bool
    {
        return false;
    }

    public function attemptLifetimeMinutes(): int
    {
        return 60;
    }

    public function openTransaction(Payment $payment): ?string
    {
        return null;
    }

    /**
     * Options de `openKkiapayWidget()`, pre-remplies avec le compte du client.
     *
     * KkiaPay refuse une reference deja enregistree (PARTNER_ID_ALREADY_EXIST) :
     * un suffixe la rend unique a chaque ouverture, pour qu'un client puisse
     * reessayer le meme paiement. `paymentReference()` l'enleve.
     *
     * @return array<string, mixed>
     */
    public function checkoutConfig(Payment $payment): array
    {
        $payment->loadMissing('reservation.user');
        $user = $payment->reservation->user;

        return [
            'widget_url' => (string) config('kkiapay.widget_url'),
            'public_key' => $this->publicKey(),
            'sandbox' => $this->isSandbox(),
            'amount' => (int) $payment->amount,
            'reference' => $payment->transaction_id.'-'.Str::lower(Str::random(6)),
            'customer' => [
                'name' => (string) ($user?->name ?? ''),
                'email' => (string) ($user?->email ?? ''),
                'phone' => (string) BeninPhoneNumber::national($user?->phone),
            ],
        ];
    }

    /** Notre reference, sans le suffixe propre a chaque ouverture du widget. */
    public static function paymentReference(string $reference): string
    {
        return Str::before(trim($reference, " \t\n\r\0\x0B\""), '-');
    }

    public function verifyTransaction(string $reference): KkiapayTransaction
    {
        try {
            $response = Http::baseUrl((string) config('kkiapay.base_url'))
                // En sandbox, la cle publique suffit pour relire une transaction.
                ->withHeaders(array_filter([
                    'X-API-KEY' => $this->publicKey(),
                    'X-PRIVATE-KEY' => (string) config('kkiapay.private_key'),
                    'X-SECRET-KEY' => (string) config('kkiapay.secret'),
                ]))
                ->acceptJson()
                ->timeout(max(5, (int) config('kkiapay.timeout', 20)))
                ->connectTimeout(10)
                // Simple lecture : un nouvel essai apres coupure reseau est sans risque.
                ->retry(2, 300, fn ($exception) => $exception instanceof ConnectionException, throw: false)
                ->post('/api/v1/transactions/status', ['transactionId' => $reference]);
        } catch (ConnectionException $exception) {
            Log::warning('KkiaPay injoignable', ['error' => $exception->getMessage()]);

            return KkiapayTransaction::unreachable();
        }

        if (in_array($response->status(), [401, 403], true)) {
            Log::error('KkiaPay refuse les clés : vérifier KKIAPAY_PUBLIC_KEY, KKIAPAY_PRIVATE_KEY, KKIAPAY_SECRET et KKIAPAY_SANDBOX.', [
                'http_status' => $response->status(),
                'reason' => $response->json('reason'),
            ]);
        }

        return new KkiapayTransaction($response->status(), (array) ($response->json() ?? []), $reference);
    }

    /**
     * KkiaPay renvoie tel quel, dans `x-kkiapay-secret`, le secret choisi en
     * creant le webhook : le corps n'est donc pas signe, il ne sert que de signal.
     */
    public function readNotification(string $body, array $headers): ?array
    {
        $secret = config('kkiapay.webhook_secret');
        assert(is_string($secret));

        // Un secret vide accepterait n'importe quel envoi.
        if ($secret === '' || ! hash_equals($secret, $headers['x-kkiapay-secret'] ?? '')) {
            throw new NotificationMustBeSigned;
        }

        $event = json_decode($body, true);

        if (! is_array($event)) {
            throw new NotificationMustBeReadable;
        }

        $transaction = $event['transactionId'] ?? null;
        $reference = $event['partnerId'] ?? null;

        // Meme format que la reference annoncee par le navigateur.
        if (! is_string($transaction) || preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $transaction) !== 1) {
            return null;
        }

        return [
            'transaction' => $transaction,
            'payment_references' => is_string($reference) ? [self::paymentReference($reference)] : [],
            'status' => null,
            'amount' => null,
            'channel' => null,
            'failure_message' => null,
            'delivery_id' => null,
        ];
    }

    private function isSandbox(): bool
    {
        return (bool) config('kkiapay.sandbox', true);
    }

    /**
     * Cle remise au navigateur. Une cle privee ou secrete n'y part jamais : les
     * lignes du `.env` ont pu etre inversees.
     *
     * @throws PaymentException
     */
    private function publicKey(): string
    {
        $key = config('kkiapay.public_key');
        assert(is_string($key));

        if (in_array($key, [config('kkiapay.private_key'), config('kkiapay.secret')], true) || preg_match('/^t?[ps]k_/', $key) === 1) {
            Log::error('KkiaPay : KKIAPAY_PUBLIC_KEY contient une clé privée ou secrète.');

            throw new PaymentException('Le paiement en ligne n\'est pas encore disponible. Réessayez plus tard.', 503);
        }

        return $key;
    }
}
