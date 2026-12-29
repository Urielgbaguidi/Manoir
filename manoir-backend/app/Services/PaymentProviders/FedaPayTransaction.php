<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Services\Payments\PaymentChannel;
use App\Services\Payments\ProviderTransaction;

/**
 * Reponse de FedaPay pour une transaction, ou absence de reponse.
 *
 * L'API l'enveloppe sous la cle « v1/transaction ». Statuts documentes :
 * pending, approved, declined, canceled, refunded, transferred, expired (et
 * les variantes *_partially_refunded).
 */
final readonly class FedaPayTransaction implements ProviderTransaction
{
    /** @var array<string, mixed> */
    public array $body;

    /**
     * @param  array<string, mixed>  $response
     */
    public function __construct(public ?int $httpStatus, array $response)
    {
        $this->body = (array) ($response['v1/transaction'] ?? $response);
    }

    public static function unreachable(): self
    {
        return new self(null, []);
    }

    public function reachedProvider(): bool
    {
        // Une erreur 5xx ne dit rien de la transaction.
        return $this->httpStatus !== null && $this->httpStatus < 500;
    }

    public function found(): bool
    {
        return $this->httpStatus !== null
            && $this->httpStatus >= 200
            && $this->httpStatus < 300
            && $this->id() !== null
            && is_string($this->body['status'] ?? null);
    }

    public function id(): ?string
    {
        $id = $this->body['id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : null;
    }

    public function status(): ?string
    {
        if (! $this->found()) {
            return null;
        }

        return match (strtolower((string) $this->body['status'])) {
            // `transferred` : deja paye, puis verse sur le compte marchand.
            'approved', 'transferred' => 'SUCCESSFUL',
            // Refus : non definitif chez FedaPay, le client peut retenter.
            'declined' => 'DECLINED',
            // Annule par le client sans payer : la meme transaction reste payable.
            'canceled' => 'PENDING',
            'expired', 'refunded' => 'FAILED',
            default => 'PENDING',
        };
    }

    public function amount(): ?int
    {
        $amount = $this->body['amount'] ?? null;

        return is_numeric($amount) ? (int) round((float) $amount) : null;
    }

    public function paymentReference(): ?string
    {
        $metadata = $this->body['custom_metadata'] ?? null;

        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        foreach ([
            $this->body['merchant_reference'] ?? null,
            is_array($metadata) ? ($metadata[FedaPayPaymentProvider::PAYMENT_REFERENCE_KEY] ?? null) : null,
        ] as $reference) {
            if (is_string($reference) && trim($reference) !== '') {
                return trim($reference);
            }
        }

        return null;
    }

    public function channel(): ?string
    {
        return PaymentChannel::normalize($this->body['mode'] ?? null);
    }

    public function failureMessage(): ?string
    {
        $status = $this->body['status'] ?? null;

        return is_string($status) ? mb_substr('FedaPay : '.$status, 0, 250) : null;
    }
}
