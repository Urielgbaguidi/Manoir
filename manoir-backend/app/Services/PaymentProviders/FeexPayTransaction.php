<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Services\Payments\PaymentChannel;
use App\Services\Payments\ProviderTransaction;

/**
 * Reponse de FeexPay a la route de statut d'un payin, ou absence de reponse.
 *
 * Champs documentes : reference, amount, phoneNumber, status (PENDING,
 * SUCCESSFUL, FAILED), callback_info, reason, description, date.
 */
final readonly class FeexPayTransaction implements ProviderTransaction
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public ?int $httpStatus,
        public array $body,
    ) {}

    public static function unreachable(): self
    {
        return new self(null, []);
    }

    public function reachedProvider(): bool
    {
        return $this->httpStatus !== null;
    }

    public function found(): bool
    {
        return $this->httpStatus !== null
            && $this->httpStatus >= 200
            && $this->httpStatus < 300
            && is_string($this->body['status'] ?? null);
    }

    public function status(): ?string
    {
        if (! $this->found()) {
            return null;
        }

        return self::normalizeStatus((string) $this->body['status']);
    }

    /**
     * Statut FeexPay, lu par l'API ou recu par le webhook. Un statut inconnu
     * laisse le paiement en attente : un echec serait definitif et ferait ignorer
     * le succes qui peut suivre.
     */
    public static function normalizeStatus(string $status): string
    {
        return match (strtoupper(trim($status))) {
            'SUCCESSFUL', 'SUCCESS' => 'SUCCESSFUL',
            'FAILED', 'TIMEOUT', 'INSUFFICIENT_FUNDS', 'CANCELLED', 'CANCELED' => 'FAILED',
            default => 'PENDING',
        };
    }

    /** Null aussi si le paiement est dans une autre devise : il ne prouve rien. */
    public function amount(): ?int
    {
        return self::amountFrom($this->body);
    }

    /**
     * Montant en FCFA lu dans une reponse ou une notification FeexPay. FeexPay
     * n'indique pas toujours la devise : seule une autre devise annoncee ecarte
     * le montant (30 000 nairas ne valent pas 30 000 FCFA).
     *
     * @param  array<string, mixed>  $body
     */
    public static function amountFrom(array $body): ?int
    {
        $amount = $body['amount'] ?? null;
        $currency = $body['currency'] ?? null;
        $isForeign = is_string($currency)
            && trim($currency) !== ''
            && ! in_array(strtoupper(trim($currency)), ['XOF', 'XAF', 'CFA', 'FCFA', 'F CFA'], true);

        return is_numeric($amount) && ! $isForeign ? (int) round((float) $amount) : null;
    }

    public function paymentReference(): ?string
    {
        $info = $this->body['callback_info'] ?? null;

        if (is_string($info)) {
            $info = json_decode($info, true);
        }

        $reference = is_array($info) ? ($info[FeexPayPaymentProvider::PAYMENT_REFERENCE_KEY] ?? null) : null;

        return is_string($reference) && trim($reference) !== '' ? trim($reference) : null;
    }

    public function channel(): ?string
    {
        $description = $this->body['description'] ?? null;

        if (is_string($description) && str_starts_with(strtolower($description), 'paiement par carte')) {
            return 'card';
        }

        foreach (['reseau', 'network', 'operator', 'payment_method'] as $key) {
            $channel = PaymentChannel::normalize($this->body[$key] ?? null);

            if ($channel !== null) {
                return $channel;
            }
        }

        return null;
    }

    public function failureMessage(): ?string
    {
        foreach (['reason', 'responsemsg', 'message'] as $key) {
            if (isset($this->body[$key]) && is_string($this->body[$key]) && $this->body[$key] !== '') {
                return mb_substr($this->body[$key], 0, 250);
            }
        }

        return null;
    }
}
