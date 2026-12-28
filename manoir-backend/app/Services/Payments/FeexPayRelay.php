<?php

namespace App\Services\Payments;

use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Relais entre la fenetre FeexPay (navigateur) et l'API FeexPay.
 *
 * Le SDK officiel appelle FeexPay avec la cle API : elle serait visible par
 * chaque client. Le site detourne donc ses appels vers ce relais, qui ajoute la
 * cle cote serveur et impose lui-meme la boutique, le montant, la devise et la
 * reference du paiement : ce que le navigateur annonce la-dessus est ignore.
 */
class FeexPayRelay
{
    /** Operation demandee par le site => route FeexPay appelee. */
    public const OPERATIONS = [
        'mobile' => '/api/transactions/requesttopay/integration',
        'card' => '/api/transactions/public/requesttopay/init',
        'bmo' => '/api/transactions/public/requesttopay/bmo',
        'bmo-confirm' => '/api/transactions/public/requesttopay/bmo/confirm',
        'bmo-cancel' => '/api/transactions/public/requesttopay/bmo/cancel',
    ];

    /** Suites d'une transaction deja creee : ni montant ni boutique. */
    private const FOLLOW_UPS = ['bmo-confirm', 'bmo-cancel'];

    /** Champs saisis par le client, transmis tels quels. Tout autre champ est ignore. */
    private const CUSTOMER_FIELDS = [
        'phoneNumber', 'country', 'reseau', 'first_name', 'last_name', 'email', 'otp', 'reference',
        'address', 'city', 'zip', 'description', 'merchant_domain', 'payment_interface',
        'return_url', 'callback_url', 'error_callback_url',
    ];

    private const MAX_FIELD_LENGTH = 1000;

    /** Le client suit sa transaction pendant quelques minutes ; large marge. */
    private const REFERENCE_TTL_HOURS = 24;

    /**
     * @param  array<string, mixed>  $input  corps envoye par le SDK
     *
     * @throws PaymentException
     */
    public function send(Payment $payment, string $operation, array $input): Response
    {
        $this->ensureCanPay($payment);

        $fields = array_filter(
            Arr::only($input, self::CUSTOMER_FIELDS),
            fn (mixed $value): bool => is_scalar($value) && mb_strlen((string) $value) <= self::MAX_FIELD_LENGTH
        );

        $reference = (string) ($fields['reference'] ?? '');
        $isFollowUp = in_array($operation, self::FOLLOW_UPS, true);
        if ($isFollowUp || $reference !== '') {
            $this->ensureOwnReference($payment, $reference);
        }

        // Banques et portefeuilles du Nigeria : debites en nairas, pas en FCFA.
        if (preg_match('/\bNG$|^(BANK|USSD|ENAIRA)/i', trim((string) ($fields['reseau'] ?? ''))) === 1) {
            throw new PaymentException('Ce moyen de paiement n\'est pas accepté. Payez par Mobile Money ou par carte.');
        }

        $body = $isFollowUp
            ? Arr::only($fields, ['reference', 'otp'])
            : [...$fields, ...$this->imposedFields($payment, $operation, $input)];

        $response = $this->call(fn (PendingRequest $http) => $http->post(self::OPERATIONS[$operation], $body));

        if ($response->successful() && ! $isFollowUp) {
            foreach (['reference', 'order_id'] as $key) {
                $created = $response->json($key);
                if (is_string($created) && $created !== '') {
                    Cache::put($this->referenceKey($created), $payment->id, now()->addHours(self::REFERENCE_TTL_HOURS));
                }
            }
        }

        return $response;
    }

    /**
     * Statut d'une transaction de CE paiement : un client ne lit pas celle d'un autre.
     *
     * @throws PaymentException
     */
    public function status(Payment $payment, string $reference): Response
    {
        $this->ensureOwnReference($payment, $reference);

        return $this->call(fn (PendingRequest $http) => $http->get(
            '/api/transactions/public/single/status/'.rawurlencode($reference)
        ));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function imposedFields(Payment $payment, string $operation, array $input): array
    {
        $amount = (int) $payment->amount;

        return [
            'shop' => (string) config('feexpay.shop_id'),
            // Le SDK envoie un texte pour certains reseaux : meme type que lui.
            'amount' => is_string($input['amount'] ?? null) ? (string) $amount : $amount,
            'callback_info' => [FeexPayClient::PAYMENT_REFERENCE_KEY => (string) $payment->transaction_id],
            // La route B-MO ne connait ni devise ni custom_id.
            ...($operation === 'bmo' ? [] : [
                'currency' => (string) config('feexpay.currency', 'XOF'),
                'custom_id' => (string) $payment->transaction_id,
            ]),
        ];
    }

    /**
     * Le site declare l'envoi juste avant (PaymentService::markSubmitted) : c'est
     * la que l'heure limite est controlee et que les dates sont bloquees.
     */
    private function ensureCanPay(Payment $payment): void
    {
        if ($payment->provider !== 'feexpay' || $payment->isFinal() || $payment->submittedAt() === null) {
            throw new PaymentException('Ce paiement ne peut plus être envoyé. Actualisez la page.');
        }
    }

    private function ensureOwnReference(Payment $payment, string $reference): void
    {
        if ($reference === ''
            || ($payment->provider_reference !== $reference && Cache::get($this->referenceKey($reference)) !== $payment->id)) {
            throw new PaymentException('Transaction introuvable.', 404);
        }
    }

    private function referenceKey(string $reference): string
    {
        return 'feexpay-relay:'.sha1($reference);
    }

    /**
     * Jamais de nouvel essai automatique : un debit pourrait partir deux fois.
     *
     * @param  callable(PendingRequest): Response  $request
     */
    private function call(callable $request): Response
    {
        if (blank(config('feexpay.api_key'))) {
            throw new PaymentException('Le paiement en ligne n\'est pas encore disponible. Réessayez plus tard.', 503);
        }

        try {
            return $request(Http::baseUrl((string) config('feexpay.base_url'))
                ->withToken((string) config('feexpay.api_key'))
                ->withHeaders(['Origin' => rtrim((string) config('app.frontend_url'), '/')])
                ->acceptJson()
                ->asJson()
                ->connectTimeout(10)
                ->timeout(max(5, (int) config('feexpay.timeout', 30))));
        } catch (ConnectionException $exception) {
            Log::warning('FeexPay injoignable (relais)', ['error' => $exception->getMessage()]);

            // La demande a pu arriver malgre tout : 5xx, le paiement reste suivi.
            throw new PaymentException('FeexPay ne répond pas. Réessayez dans un instant.', 504);
        }
    }
}
