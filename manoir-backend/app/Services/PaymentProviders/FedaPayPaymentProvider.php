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
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * FedaPay, avec la fenetre officielle Checkout.js ou sa page hebergee
 * (FEDAPAY_CHECKOUT_MODE).
 *
 * 1. POST /transactions (cle secrete) : montant, client et notre reference ;
 * 2. le client paie cette transaction dans Checkout.js (cle publique), ou sur
 *    la page FedaPay dont le lien vient de POST /transactions/{id}/token ;
 * 3. GET /transactions/{id} (cle secrete) : seule source du statut.
 */
final readonly class FedaPayPaymentProvider implements PaymentProvider
{
    /** Cle de `custom_metadata` qui porte la reference de notre paiement. */
    public const PAYMENT_REFERENCE_KEY = 'manoir_payment';

    private const UNAVAILABLE_MESSAGE = 'Le service de paiement ne répond pas. Aucun montant n\'a été débité : réessayez dans un instant.';

    public function name(): string
    {
        return 'fedapay';
    }

    /** Environnement de test declare, ou cle de test oubliee en mode reel. */
    public function usesTestMoney(): bool
    {
        return config('fedapay.environment') !== 'live'
            || str_starts_with((string) config('fedapay.public_key'), 'pk_sandbox_')
            || str_starts_with((string) config('fedapay.secret_key'), 'sk_sandbox_');
    }

    /** Le sandbox FedaPay a de vraies transactions de test : tout est verifie. */
    public function trustsWidgetResult(): bool
    {
        return false;
    }

    public function opensTransactionServerSide(): bool
    {
        return true;
    }

    public function alwaysReturnsPaymentReference(): bool
    {
        return false;
    }

    /** FedaPay expire une transaction non payee au bout de 24 heures. */
    public function attemptLifetimeMinutes(): int
    {
        return 23 * 60;
    }

    public function openTransaction(Payment $payment): string
    {
        $payload = $this->transactionPayload($payment);
        $transaction = $this->create($payload);

        // Un numero refuse ne doit pas empecher de payer : le client le saisit
        // de toute facon dans la fenetre FedaPay.
        if (! $transaction->found()
            && in_array($transaction->httpStatus, [400, 422], true)
            && isset($payload['customer']['phone_number'])) {
            unset($payload['customer']['phone_number']);
            $transaction = $this->create($payload);
        }

        // Reponse perdue en route, ou reference deja prise par un premier appel :
        // la transaction existe peut-etre deja.
        if (! $transaction->found()) {
            $existing = $this->get('/transactions/merchant/'.rawurlencode((string) $payment->transaction_id));

            if ($existing->found() && $existing->paymentReference() === $payment->transaction_id) {
                $transaction = $existing;
            }
        }

        if (! $transaction->found()) {
            Log::error('FedaPay : creation de la transaction impossible', [
                'payment_id' => $payment->id,
                'http_status' => $transaction->httpStatus,
                'message' => $transaction->body['message'] ?? null,
                'errors' => $transaction->body['errors'] ?? null,
            ]);

            throw new PaymentException(self::UNAVAILABLE_MESSAGE, 502);
        }

        return (string) $transaction->id();
    }

    /**
     * @return array<string, mixed>
     */
    public function checkoutConfig(Payment $payment): array
    {
        return [
            'checkout_url' => (string) config('fedapay.checkout_url'),
            'public_key' => $this->publicKey(),
            'environment' => $this->environment(),
            'transaction_id' => (int) $payment->provider_reference,
            'payment_url' => $this->usesHostedPage() ? $this->paymentUrl($payment) : null,
        ];
    }

    /**
     * Signature : `X-FEDAPAY-SIGNATURE` = « t=<horodatage>,s=<signature> », ou
     *
     *   signature = HEX(HMAC_SHA256(secret, horodatage + "." + corps_brut))
     */
    public function readNotification(string $body, array $headers): ?array
    {
        if (! $this->signatureIsValid($body, $headers['x-fedapay-signature'] ?? '')) {
            throw new NotificationMustBeSigned;
        }

        $event = json_decode($body, true);

        if (! is_array($event)) {
            throw new NotificationMustBeReadable;
        }

        $name = $event['name'] ?? $event['type'] ?? null;
        $transaction = $this->notifiedTransaction($event);

        // Clients, versements... ne concernent pas les paiements des sejours.
        if (! is_string($name) || ! str_starts_with($name, 'transaction.') || $transaction === null) {
            return null;
        }

        return [
            'transaction' => $transaction,
            'payment_references' => [],
            'status' => null,
            'amount' => null,
            'channel' => null,
            'failure_message' => null,
            'delivery_id' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function notifiedTransaction(array $event): ?string
    {
        $entity = $event['entity'] ?? null;

        if (is_string($entity)) {
            $entity = json_decode($entity, true);
        }

        $id = (is_array($entity) ? ($entity['id'] ?? null) : null) ?? $event['object_id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : null;
    }

    private function signatureIsValid(string $body, string $header): bool
    {
        $secret = config('fedapay.webhook_secret');
        assert(is_string($secret));

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $item) {
            [$key, $value] = array_pad(explode('=', trim($item), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = $value;
            } elseif ($key === 's' && $value !== '') {
                $signatures[] = $value;
            }
        }

        // Un secret vide laisserait n'importe qui signer, et un envoi trop
        // ancien peut etre un message intercepte puis rejoue.
        if ($secret === ''
            || $timestamp === null
            || abs(time() - (int) $timestamp) > max(1, (int) config('fedapay.webhook_tolerance', 300))) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

        return array_any($signatures, fn (string $signature): bool => hash_equals($expected, $signature));
    }

    private function environment(): string
    {
        return config('fedapay.environment') === 'live' ? 'live' : 'sandbox';
    }

    /**
     * Cle remise au navigateur. Une cle d'un autre type n'y part jamais : les
     * deux lignes du `.env` ont pu etre inversees.
     *
     * @throws PaymentException
     */
    private function publicKey(): string
    {
        $key = config('fedapay.public_key');
        assert(is_string($key));

        if (! str_starts_with($key, "pk_{$this->environment()}_")) {
            Log::error("FedaPay : FEDAPAY_PUBLIC_KEY doit commencer par pk_{$this->environment()}_.");

            throw new PaymentException('Le paiement en ligne n\'est pas encore disponible. Réessayez plus tard.', 503);
        }

        return $key;
    }

    private function usesHostedPage(): bool
    {
        return config('fedapay.checkout_mode') === 'page';
    }

    /**
     * Lien de la page de paiement FedaPay pour cette transaction.
     *
     * @throws PaymentException
     */
    private function paymentUrl(Payment $payment): string
    {
        $response = $this->request(fn (PendingRequest $http): Response => $http
            ->post('/transactions/'.rawurlencode((string) $payment->provider_reference).'/token'));
        $url = $response?->json('url');
        $parts = is_string($url) ? parse_url($url) : false;

        // Le client n'est envoye que vers FedaPay.
        if (! $response?->successful()
            || ! is_array($parts)
            || ($parts['scheme'] ?? null) !== 'https'
            || ! str_ends_with($parts['host'] ?? '', '.fedapay.com')) {
            Log::error('FedaPay : lien de paiement indisponible', [
                'payment_id' => $payment->id,
                'http_status' => $response?->status(),
            ]);

            throw new PaymentException(self::UNAVAILABLE_MESSAGE, 502);
        }

        return $url;
    }

    public function verifyTransaction(string $reference): FedaPayTransaction
    {
        return $this->get('/transactions/'.rawurlencode($reference));
    }

    /**
     * @return array<string, mixed>
     */
    private function transactionPayload(Payment $payment): array
    {
        $payment->loadMissing('reservation.user');
        $user = $payment->reservation->user;
        $reference = (string) $payment->transaction_id;
        $parts = preg_split('/\s+/', trim((string) $user?->name)) ?: [];
        $firstName = (string) array_shift($parts);
        $phone = BeninPhoneNumber::national($user?->phone);

        return array_filter([
            'description' => 'Le Manoir, '.($payment->stay_extension_id ? 'prolongation ' : 'sejour ').$payment->reservation->reference(),
            'amount' => (int) $payment->amount,
            'currency' => ['iso' => (string) config('fedapay.currency', 'XOF')],
            'merchant_reference' => $reference,
            'custom_metadata' => [self::PAYMENT_REFERENCE_KEY => $reference],
            'customer' => array_filter([
                'firstname' => $firstName,
                'lastname' => implode(' ', $parts) ?: $firstName,
                'email' => (string) $user?->email,
                'phone_number' => $phone ? ['number' => $phone, 'country' => 'bj'] : null,
            ]),
            // Retour apres la page hebergee : FedaPay ajoute `id` et `status`,
            // qui ne servent pas de preuve, le statut est relu par le serveur.
            'callback_url' => $this->usesHostedPage()
                ? $payment->returnUrl()
                : null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function create(array $payload): FedaPayTransaction
    {
        // Pas de nouvel essai automatique : il pourrait creer un doublon.
        return $this->send(fn (PendingRequest $http): Response => $http->post('/transactions', $payload));
    }

    private function get(string $path): FedaPayTransaction
    {
        // Simple lecture : un nouvel essai apres coupure reseau est sans risque.
        return $this->send(fn (PendingRequest $http): Response => $http
            ->retry(2, 300, fn ($exception) => $exception instanceof ConnectionException, throw: false)
            ->get($path));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): FedaPayTransaction
    {
        $response = $this->request($call);

        return $response
            ? new FedaPayTransaction($response->status(), (array) ($response->json() ?? []))
            : FedaPayTransaction::unreachable();
    }

    /**
     * Null si FedaPay est injoignable.
     *
     * @param  callable(PendingRequest): Response  $call
     */
    private function request(callable $call): ?Response
    {
        $secret = config('fedapay.secret_key');
        assert(is_string($secret));

        try {
            return $call(Http::baseUrl((string) config('fedapay.base_url'))
                ->withToken($secret)
                ->acceptJson()
                ->timeout(max(5, (int) config('fedapay.timeout', 20)))
                ->connectTimeout(10));
        } catch (ConnectionException $exception) {
            Log::warning('FedaPay injoignable', ['error' => $exception->getMessage()]);

            return null;
        }
    }
}
