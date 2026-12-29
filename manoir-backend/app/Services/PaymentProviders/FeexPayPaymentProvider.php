<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Contracts\Services\PaymentProvider;
use App\Exceptions\NotificationMustBeReadable;
use App\Exceptions\NotificationMustBeSigned;
use App\Models\Payment;
use App\Models\User;
use App\Services\Payments\BeninPhoneNumber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * FeexPay (API v2) avec la fenetre du SDK JavaScript officiel.
 *
 * - Navigateur : SDK JavaScript officiel (`FeexPayButton`). La cle API reste
 *   sur le serveur (FEEXPAY_API_KEY) : le SDK recoit un jeton factice et ses
 *   appels passent par FeexPayPaymentRelay. L'API fournit aussi les informations du
 *   compte (nom, prenom, e-mail, telephone) qui pre-remplissent la fenetre.
 * - Serveur (LIVE) : chaque paiement annonce par le SDK est verifie
 *   GET {base}/api/transactions/public/single/status/{reference}.
 * - SANDBOX : le SDK officiel simule le paiement sans appeler FeexPay ; le
 *   resultat qu'il annonce est alors retenu (mode de test uniquement).
 */
final readonly class FeexPayPaymentProvider implements PaymentProvider
{
    /** Cle de `callback_info` qui porte la reference de notre paiement. */
    public const PAYMENT_REFERENCE_KEY = 'manoir_payment';

    /**
     * Jetons factices remis au SDK, sans aucun droit chez FeexPay. Le SDK exige
     * seulement qu'un jeton LIVE commence par « fp_ », et l'inverse en SANDBOX.
     */
    public const PLACEHOLDER_TOKEN_LIVE = 'fp_relais_manoir';

    public const PLACEHOLDER_TOKEN_SANDBOX = 'relais_manoir';

    public function name(): string
    {
        return 'feexpay';
    }

    /** Mode SANDBOX, ou cle de test oubliee en LIVE. */
    public function usesTestMoney(): bool
    {
        return $this->isSandbox() || preg_match('/^test_/i', (string) config('feexpay.api_key')) === 1;
    }

    /**
     * En SANDBOX, le SDK officiel simule le Mobile Money (reference factice,
     * inconnue de FeexPay) : son resultat est alors retenu. Jamais en LIVE.
     */
    public function trustsWidgetResult(): bool
    {
        return $this->isSandbox();
    }

    /** Le SDK FeexPay cree lui-meme la transaction, dans le navigateur. */
    public function opensTransactionServerSide(): bool
    {
        return false;
    }

    public function alwaysReturnsPaymentReference(): bool
    {
        return true;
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
     * Options de `FeexPayButton.init()` et informations du compte qui
     * pre-remplissent la fenetre FeexPay.
     *
     * `custom_id` et `callback_info` portent la reference de CE paiement :
     * FeexPay renvoie `callback_info` a la verification, ce qui relie la
     * transaction au paiement.
     *
     * @return array<string, mixed>
     */
    public function checkoutConfig(Payment $payment): array
    {
        $payment->loadMissing('reservation.user');
        $user = $payment->reservation->user;
        [$firstName, $lastName] = $this->splitName($user);

        return [
            'sdk_url' => (string) config('feexpay.sdk_url'),
            'token' => $this->isSandbox() ? self::PLACEHOLDER_TOKEN_SANDBOX : self::PLACEHOLDER_TOKEN_LIVE,
            'shop_id' => (string) config('feexpay.shop_id'),
            'mode' => $this->isSandbox() ? 'SANDBOX' : 'LIVE',
            'amount' => (int) $payment->amount,
            'currency' => (string) config('feexpay.currency', 'XOF'),
            'custom_id' => (string) $payment->transaction_id,
            // 40 caracteres maximum, sans caractere special (exigence FeexPay).
            'description' => mb_substr('Le Manoir '.$payment->transaction_id, 0, 40),
            'callback_info' => [self::PAYMENT_REFERENCE_KEY => (string) $payment->transaction_id],
            // Compte du client (base de donnees) : pre-remplit la fenetre.
            'customer' => [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => (string) ($user?->email ?? ''),
                'phone' => (string) BeninPhoneNumber::national($user?->phone),
            ],
        ];
    }

    public function verifyTransaction(string $reference): FeexPayTransaction
    {
        $key = config('feexpay.api_key');
        assert(is_string($key));

        try {
            $response = Http::baseUrl((string) config('feexpay.base_url'))
                ->withToken($key)
                ->acceptJson()
                ->timeout(max(5, (int) config('feexpay.timeout', 20)))
                ->connectTimeout(10)
                // Lecture de statut : un nouvel essai apres coupure reseau est sans risque.
                ->retry(
                    max(1, (int) config('feexpay.retries', 2) + 1),
                    500,
                    fn ($exception) => $exception instanceof ConnectionException,
                    throw: false,
                )
                ->get('/api/transactions/public/single/status/'.rawurlencode($reference));
        } catch (ConnectionException $exception) {
            Log::warning('FeexPay injoignable (verification)', ['error' => $exception->getMessage()]);

            return FeexPayTransaction::unreachable();
        }

        return new FeexPayTransaction($response->status(), (array) ($response->json() ?? []));
    }

    /**
     * FeexPay signe chaque envoi avec un secret propre a l'URL :
     *
     *   signature = HEX(HMAC_SHA256(secret, timestamp + "." + delivery_id + "." + corps_brut))
     *
     * L'envoi fait foi : il porte le statut et le montant, sans relecture.
     */
    public function readNotification(string $body, array $headers): ?array
    {
        $deliveryId = $headers['x-feexpay-delivery-id'] ?? '';
        $event = $headers['x-feexpay-event'] ?? '';

        if (! $this->signatureIsValid($body, $deliveryId, $headers)) {
            throw new NotificationMustBeSigned;
        }

        // Les evenements de payout ne concernent pas les paiements clients.
        if ($event !== '' && ! str_starts_with($event, 'transaction.')) {
            return null;
        }

        $payload = json_decode($body, true);

        if (! is_array($payload)) {
            throw new NotificationMustBeReadable;
        }

        // Un evenement sandbox n'est jamais un paiement reel : ignore en LIVE,
        // comme le recommande FeexPay.
        $environment = $payload['env'] ?? null;

        if (! $this->isSandbox() && is_string($environment) && strtolower(trim($environment)) === 'sandbox') {
            Log::warning('FeexPay webhook : evenement sandbox ignore en LIVE.', ['delivery_id' => $deliveryId]);

            return null;
        }

        $reference = $payload['reference'] ?? null;
        $status = $payload['status'] ?? null;

        if (! is_string($reference) || trim($reference) === '' || ! is_string($status) || trim($status) === '') {
            throw new NotificationMustBeReadable;
        }

        $transaction = new FeexPayTransaction(200, $payload);

        return [
            'transaction' => trim($reference),
            'payment_references' => $this->notifiedPaymentReferences($payload),
            'status' => $transaction->status(),
            'amount' => $transaction->amount(),
            'channel' => $transaction->channel(),
            'failure_message' => $transaction->failureMessage(),
            'delivery_id' => $deliveryId,
        ];
    }

    /**
     * L'en-tete peut contenir plusieurs signatures (`v1=...,v1=...`) pendant le
     * renouvellement du secret.
     *
     * @param  array<string, string>  $headers
     */
    private function signatureIsValid(string $body, string $deliveryId, array $headers): bool
    {
        $secret = config('feexpay.webhook_secret');
        assert(is_string($secret));

        $timestamp = $headers['x-feexpay-timestamp'] ?? '';

        // Un secret vide laisserait n'importe qui signer un faux paiement, et un
        // envoi trop ancien peut etre un message intercepte puis rejoue.
        if ($secret === ''
            || $deliveryId === ''
            || ! ctype_digit($timestamp)
            || abs(time() - (int) $timestamp) > max(1, (int) config('feexpay.webhook_tolerance', 300))) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$deliveryId.'.'.$body, $secret);

        return array_any(explode(',', $headers['x-feexpay-signature'] ?? ''), function (string $candidate) use ($expected): bool {
            [$version, $value] = array_pad(explode('=', trim($candidate), 2), 2, '');

            return $version === 'v1' && hash_equals($expected, $value);
        });
    }

    /**
     * Nos references portees par un envoi FeexPay.
     *
     * `callback_info` peut etre un objet, un JSON serialise en chaine, ou une
     * chaine simple selon le canal et la version de l'API.
     *
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function notifiedPaymentReferences(array $payload): array
    {
        $callbackInfo = $payload['callback_info'] ?? null;

        if (is_string($callbackInfo)) {
            $callbackInfo = json_decode($callbackInfo, true) ?? $callbackInfo;
        }

        $candidates = is_array($callbackInfo)
            ? array_map(fn (string $key): mixed => $callbackInfo[$key] ?? null, [self::PAYMENT_REFERENCE_KEY, 'custom_id', 'order_id', 'transaction_id'])
            : [$callbackInfo];

        $candidates[] = $payload['custom_id'] ?? null;
        $candidates[] = $payload['order_id'] ?? null;

        // Dernier recours : la description du paiement contient notre reference.
        $description = $payload['description'] ?? null;
        if (is_string($description) && preg_match('/\b(MANOIR[A-Z0-9]+)\b/', $description, $matches) === 1) {
            $candidates[] = $matches[1];
        }

        $references = array_map(trim(...), array_filter($candidates, is_string(...)));

        return array_values(array_unique(array_filter($references, fn (string $reference): bool => $reference !== '')));
    }

    private function isSandbox(): bool
    {
        return config('feexpay.mode') !== 'LIVE';
    }

    /**
     * Prenom (premier mot) et nom (le reste) du compte.
     *
     * @return array{0: string, 1: string}
     */
    private function splitName(?User $user): array
    {
        $parts = preg_split('/\s+/', trim((string) ($user?->name ?? ''))) ?: [];
        $first = (string) array_shift($parts);
        $last = trim(implode(' ', $parts));

        return [$first, $last];
    }
}
