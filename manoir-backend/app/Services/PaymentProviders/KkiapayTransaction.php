<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Services\Payments\PaymentChannel;
use App\Services\Payments\ProviderTransaction;

/**
 * Reponse de KkiaPay pour une transaction, ou absence de reponse.
 *
 * Statuts du SDK officiel : SUCCESS, PENDING, FAILED, INSUFFICIENT_FUND,
 * REVERTED, et TRANSACTION_NOT_FOUND / INVALID_TRANSACTION quand elle
 * n'existe pas ou n'appartient pas au compte.
 */
final readonly class KkiapayTransaction implements ProviderTransaction
{
    private const UNKNOWN_STATUSES = ['TRANSACTION_NOT_FOUND', 'INVALID_TRANSACTION', 'INVALID_TRANSACTION_TYPE'];

    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public ?int $httpStatus,
        public array $body,
        private string $requestedId = '',
    ) {}

    public static function unreachable(): self
    {
        return new self(null, []);
    }

    public function reachedProvider(): bool
    {
        // Une erreur 5xx, ou des cles refusees, ne disent rien de la transaction.
        return $this->httpStatus !== null
            && $this->httpStatus < 500
            && ! in_array($this->httpStatus, [401, 403, 429], true);
    }

    public function found(): bool
    {
        $status = $this->body['status'] ?? null;
        $id = $this->body['transactionId'] ?? $this->requestedId;

        return $this->httpStatus !== null
            && $this->httpStatus >= 200
            && $this->httpStatus < 300
            && is_string($status)
            && ! in_array(strtoupper($status), self::UNKNOWN_STATUSES, true)
            && (string) $id === $this->requestedId;
    }

    public function status(): ?string
    {
        if (! $this->found()) {
            return null;
        }

        return match (strtoupper((string) $this->body['status'])) {
            'SUCCESS' => 'SUCCESSFUL',
            // Le client peut retenter dans la meme fenetre, avec une nouvelle
            // transaction : un echec ne doit pas clore le paiement.
            'FAILED', 'INSUFFICIENT_FUND' => 'DECLINED',
            // Rembourse : cet argent n'est plus encaisse.
            'REVERTED' => 'FAILED',
            default => 'PENDING',
        };
    }

    public function amount(): ?int
    {
        $amount = $this->body['amount'] ?? null;

        return is_numeric($amount) ? (int) round((float) $amount) : null;
    }

    /** `partnerId` et `state` viennent des options du widget. */
    public function paymentReference(): ?string
    {
        foreach ([$this->body['partnerId'] ?? null, $this->body['state'] ?? null] as $reference) {
            if (is_string($reference) && trim($reference) !== '') {
                return KkiapayPaymentProvider::paymentReference($reference);
            }
        }

        return null;
    }

    public function channel(): ?string
    {
        // `source_common_name` : operateur (mtn-benin) ; `source` : CARD, MOBILE_MONEY...
        return PaymentChannel::normalize($this->body['source_common_name'] ?? null)
            ?? PaymentChannel::normalize($this->body['source'] ?? null);
    }

    public function failureMessage(): ?string
    {
        $reason = $this->body['failureMessage'] ?? $this->body['failureCode'] ?? $this->body['status'] ?? null;

        return is_string($reason) ? mb_substr('KkiaPay : '.$reason, 0, 250) : null;
    }
}
