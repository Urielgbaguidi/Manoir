<?php

namespace App\Services\Payments;

use App\Models\Payment;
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
class KkiapayClient implements PaymentGateway
{
    public function name(): string
    {
        return 'kkiapay';
    }

    /**
     * La cle publique part dans le navigateur : on refuse celle qui ressemble a
     * une cle privee ou secrete, ou qui repete l'une des deux (lignes du `.env`
     * inversees).
     *
     * En sandbox, la cle publique suffit : KkiaPay l'accepte pour relire une
     * transaction (son widget fait de meme). En live, les trois sont exigees.
     */
    public function isConfigured(): bool
    {
        $public = (string) config('kkiapay.public_key');
        $private = (string) config('kkiapay.private_key');
        $secret = (string) config('kkiapay.secret');

        if ($public === '' || (! $this->isSandbox() && ($private === '' || $secret === ''))) {
            return false;
        }

        if (in_array($public, [$private, $secret], true) || preg_match('/^t?[ps]k_/', $public) === 1) {
            Log::error('KkiaPay : KKIAPAY_PUBLIC_KEY contient une cle privee ou secrete.');

            return false;
        }

        return true;
    }

    public function isSandbox(): bool
    {
        return (bool) config('kkiapay.sandbox', true);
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
            'public_key' => (string) config('kkiapay.public_key'),
            'sandbox' => $this->isSandbox(),
            'amount' => (int) $payment->amount,
            'reference' => $payment->transaction_id.'-'.Str::lower(Str::random(6)),
            'customer' => [
                'name' => (string) ($user?->name ?? ''),
                'email' => (string) ($user?->email ?? ''),
                'phone' => (string) (FeexPayClient::nationalNumber((string) ($user?->phone ?? '')) ?? ''),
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
                ->withHeaders(array_filter([
                    'X-API-KEY' => (string) config('kkiapay.public_key'),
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
            Log::error('KkiaPay refuse les cles : verifier KKIAPAY_PUBLIC_KEY, KKIAPAY_PRIVATE_KEY, KKIAPAY_SECRET et KKIAPAY_SANDBOX.', [
                'http_status' => $response->status(),
                'reason' => $response->json('reason'),
            ]);
        }

        return new KkiapayTransaction($response->status(), (array) ($response->json() ?? []), $reference);
    }
}
