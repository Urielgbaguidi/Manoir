<?php

namespace App\Services\Payments;

use App\Models\Payment;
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
class FedaPayClient implements PaymentGateway
{
    /** Cle de `custom_metadata` qui porte la reference de notre paiement. */
    public const PAYMENT_REFERENCE_KEY = 'manoir_payment';

    private const UNAVAILABLE_MESSAGE = 'Le service de paiement ne repond pas. Aucun montant n\'a ete debite : reessayez dans un instant.';

    public function name(): string
    {
        return 'fedapay';
    }

    /**
     * Les deux cles doivent etre du bon type et du bon environnement. Cela
     * evite de melanger test et argent reel, et surtout d'envoyer une cle
     * secrete au navigateur si les deux lignes du `.env` sont inversees.
     */
    public function isConfigured(): bool
    {
        $environment = (string) config('fedapay.environment');
        $public = (string) config('fedapay.public_key');
        $secret = (string) config('fedapay.secret_key');

        if ($public === '' || $secret === '') {
            return false;
        }

        if (! str_starts_with($public, "pk_{$environment}_") || ! str_starts_with($secret, "sk_{$environment}_")) {
            Log::error("FedaPay : les cles doivent commencer par pk_{$environment}_ (publique) et sk_{$environment}_ (secrete).");

            return false;
        }

        return true;
    }

    public function isSandbox(): bool
    {
        return config('fedapay.environment') !== 'live';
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
            'public_key' => (string) config('fedapay.public_key'),
            'environment' => $this->isSandbox() ? 'sandbox' : 'live',
            'transaction_id' => (int) $payment->provider_reference,
            'payment_url' => $this->usesHostedPage() ? $this->paymentUrl($payment) : null,
        ];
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
        $phone = FeexPayClient::nationalNumber((string) $user?->phone);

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
                ? rtrim((string) config('app.frontend_url'), '/')."/espace-client/reservations?reservation={$payment->reservation_id}&payment={$payment->id}"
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
        try {
            return $call(Http::baseUrl((string) config('fedapay.base_url'))
                ->withToken((string) config('fedapay.secret_key'))
                ->acceptJson()
                ->timeout(max(5, (int) config('fedapay.timeout', 20)))
                ->connectTimeout(10));
        } catch (ConnectionException $exception) {
            Log::warning('FedaPay injoignable', ['error' => $exception->getMessage()]);

            return null;
        }
    }
}
