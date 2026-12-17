<?php

namespace App\Services\Payments;

use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Moneroo, avec sa page de paiement hebergee.
 *
 * 1. POST /payments/initialize (cle secrete) : montant, client et notre
 *    reference ; Moneroo renvoie le lien de sa page ;
 * 2. le client y paie, puis revient sur sa reservation ;
 * 3. GET /payments/{id}/verify (cle secrete) : seule source du statut.
 */
class MonerooClient implements PaymentGateway
{
    /** Cle de `metadata` (chez Moneroo) qui porte la reference de notre paiement. */
    public const PAYMENT_REFERENCE_KEY = 'manoir_payment';

    /** Cle de `payments.metadata` (chez nous) qui garde le lien de la page. */
    private const CHECKOUT_URL_KEY = 'moneroo_checkout_url';

    private const UNAVAILABLE_MESSAGE = 'Le service de paiement ne repond pas. Aucun montant n\'a ete debite : reessayez dans un instant.';

    public function name(): string
    {
        return 'moneroo';
    }

    public function isConfigured(): bool
    {
        return (string) config('moneroo.secret_key') !== '';
    }

    public function isSandbox(): bool
    {
        return (bool) config('moneroo.sandbox');
    }

    /** Le sandbox Moneroo a de vrais paiements de test : tout est verifie. */
    public function trustsWidgetResult(): bool
    {
        return false;
    }

    public function opensTransactionServerSide(): bool
    {
        return true;
    }

    public function attemptLifetimeMinutes(): int
    {
        return 23 * 60;
    }

    /**
     * Le lien de la page n'est donne qu'ici : il est range dans les
     * metadonnees du paiement, que l'appelant enregistre avec la reference.
     */
    public function openTransaction(Payment $payment): string
    {
        $payload = $this->paymentPayload($payment);
        $transaction = $this->create($payload);

        // Un numero refuse ne doit pas empecher de payer : le client le saisit
        // de toute facon sur la page Moneroo.
        if (in_array($transaction->httpStatus, [400, 422], true) && isset($payload['customer']['phone'])) {
            unset($payload['customer']['phone']);
            $transaction = $this->create($payload);
        }

        $id = $transaction->id();
        $checkoutUrl = $transaction->body['checkout_url'] ?? null;

        if ($id === null || ! self::isCheckoutUrl($checkoutUrl)) {
            Log::error('Moneroo : creation du paiement impossible', [
                'payment_id' => $payment->id,
                'http_status' => $transaction->httpStatus,
                'message' => $transaction->response['message'] ?? null,
                'errors' => $transaction->response['errors'] ?? null,
            ]);

            throw new PaymentException(self::UNAVAILABLE_MESSAGE, 502);
        }

        $this->ensureExpectedEnvironment($id);

        $payment->metadata = array_merge((array) $payment->metadata, [self::CHECKOUT_URL_KEY => $checkoutUrl]);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    public function checkoutConfig(Payment $payment): array
    {
        $url = ((array) $payment->metadata)[self::CHECKOUT_URL_KEY] ?? null;

        if (! self::isCheckoutUrl($url)) {
            throw new PaymentException(self::UNAVAILABLE_MESSAGE, 502);
        }

        return ['payment_url' => $url];
    }

    public function verifyTransaction(string $reference): MonerooTransaction
    {
        // Simple lecture : un nouvel essai apres coupure reseau est sans risque.
        return $this->send(fn (PendingRequest $http): Response => $http
            ->retry(2, 300, fn ($exception) => $exception instanceof ConnectionException, throw: false)
            ->get('/payments/'.rawurlencode($reference).'/verify'));
    }

    /**
     * La cle decide seule entre test et argent reel. Si elle ne correspond pas
     * a MONEROO_SANDBOX, le client n'est pas envoye sur la page : un test ne
     * debite personne, et un paiement d'essai ne passe pas pour un vrai.
     *
     * @throws PaymentException
     */
    private function ensureExpectedEnvironment(string $id): void
    {
        $isSandbox = $this->verifyTransaction($id)->isSandbox();

        if ($isSandbox === null || $isSandbox === $this->isSandbox()) {
            return;
        }

        Log::error($isSandbox
            ? 'Moneroo : MONEROO_SECRET_KEY est une cle de test alors que MONEROO_SANDBOX=false.'
            : 'Moneroo : MONEROO_SECRET_KEY est une cle reelle alors que MONEROO_SANDBOX=true.');

        throw new PaymentException('Le paiement en ligne n\'est pas encore disponible. Reessayez plus tard.', 503);
    }

    /** Le client n'est envoye que vers Moneroo. */
    private static function isCheckoutUrl(mixed $url): bool
    {
        $parts = is_string($url) ? parse_url($url) : false;

        return is_array($parts)
            && ($parts['scheme'] ?? null) === 'https'
            && str_ends_with($parts['host'] ?? '', '.moneroo.io');
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentPayload(Payment $payment): array
    {
        $payment->loadMissing('reservation.user');
        $user = $payment->reservation->user;
        $parts = preg_split('/\s+/', trim((string) $user?->name)) ?: [];
        $firstName = (string) array_shift($parts);
        $phone = FeexPayClient::nationalNumber((string) $user?->phone);

        return [
            'amount' => (int) $payment->amount,
            'currency' => (string) config('moneroo.currency'),
            'description' => 'Le Manoir, '.($payment->stay_extension_id ? 'prolongation ' : 'sejour ').$payment->reservation->reference(),
            'return_url' => $payment->returnUrl(),
            'customer' => array_filter([
                'email' => (string) $user?->email,
                'first_name' => $firstName,
                'last_name' => implode(' ', $parts) ?: $firstName,
                'phone' => $phone ? '+229'.$phone : null,
            ]),
            'metadata' => [self::PAYMENT_REFERENCE_KEY => (string) $payment->transaction_id],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function create(array $payload): MonerooTransaction
    {
        // Pas de nouvel essai automatique : il pourrait creer un doublon.
        return $this->send(fn (PendingRequest $http): Response => $http->post('/payments/initialize', $payload));
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     */
    private function send(callable $call): MonerooTransaction
    {
        $response = null;

        try {
            $response = $call(Http::baseUrl((string) config('moneroo.base_url'))
                ->withToken((string) config('moneroo.secret_key'))
                ->acceptJson()
                ->timeout(max(5, (int) config('moneroo.timeout', 20)))
                ->connectTimeout(10));
        } catch (ConnectionException $exception) {
            Log::warning('Moneroo injoignable', ['error' => $exception->getMessage()]);
        }

        if ($response?->status() === 401) {
            Log::error('Moneroo refuse la cle : verifier MONEROO_SECRET_KEY.');
        }

        return new MonerooTransaction(
            $response?->status(),
            (array) ($response?->json() ?? []),
            sandboxAllowed: $this->isSandbox(),
            currency: (string) config('moneroo.currency'),
        );
    }
}
