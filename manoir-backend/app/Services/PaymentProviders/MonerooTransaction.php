<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Models\Payment;
use App\Services\Payments\PaymentChannel;
use App\Services\Payments\ProviderTransaction;

/**
 * Reponse de Moneroo pour un paiement, ou absence de reponse.
 *
 * L'API l'enveloppe sous `data`. Statuts documentes : initiated (le client n'a
 * rien fait), pending, puis success, failed et cancelled, tous trois definitifs.
 */
final readonly class MonerooTransaction implements ProviderTransaction
{
    /** @var array<string, mixed> */
    public array $body;

    /**
     * @param  array<string, mixed>  $response
     */
    public function __construct(
        public ?int $httpStatus,
        public array $response,
        private bool $sandboxAllowed,
        private string $currency,
    ) {
        $this->body = (array) ($response['data'] ?? []);
    }

    public function reachedProvider(): bool
    {
        // Cle refusee, limite de debit ou erreur 5xx : rien n'est dit du paiement.
        return $this->httpStatus !== null && $this->httpStatus < 500 && ! in_array($this->httpStatus, [401, 403, 429], true);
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

        return is_string($id) && preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $id) === 1 ? $id : null;
    }

    public function status(): ?string
    {
        if (! $this->found()) {
            return null;
        }

        return match (strtolower((string) $this->body['status'])) {
            // Un paiement d'essai ne regle jamais un vrai sejour.
            'success' => $this->isSandbox() === true && ! $this->sandboxAllowed ? 'PENDING' : 'SUCCESSFUL',
            // Refus de l'operateur : definitif, l'essai suivant ouvre un nouveau paiement.
            'failed' => 'FAILED',
            // Annule par le client sans payer : le paiement reste en attente.
            'cancelled', 'canceled' => Payment::PROVIDER_ABANDONED,
            default => 'PENDING',
        };
    }

    /** Null si Moneroo n'indique pas l'environnement. */
    public function isSandbox(): ?bool
    {
        $environment = $this->body['environment'] ?? null;

        return is_string($environment) && $environment !== '' ? strtolower($environment) === 'sandbox' : null;
    }

    /** Null aussi si le paiement est dans une autre devise : il ne prouve rien. */
    public function amount(): ?int
    {
        $amount = $this->body['amount'] ?? null;
        $currency = $this->body['currency'] ?? null;
        $code = is_array($currency) ? ($currency['code'] ?? null) : $currency;

        if (! is_numeric($amount) || ! is_string($code) || strtoupper($code) !== $this->currency) {
            return null;
        }

        return (int) round((float) $amount);
    }

    public function paymentReference(): ?string
    {
        $reference = $this->metadata()[MonerooPaymentProvider::PAYMENT_REFERENCE_KEY] ?? null;

        return is_string($reference) && trim($reference) !== '' ? trim($reference) : null;
    }

    public function channel(): ?string
    {
        foreach (['capture.method.short_code', 'capture.method.name', 'method.short_code', 'method.code'] as $key) {
            if ($channel = PaymentChannel::normalize(data_get($this->body, $key))) {
                return $channel;
            }
        }

        return null;
    }

    public function failureMessage(): ?string
    {
        $message = data_get($this->body, 'capture.failure_message') ?: ($this->body['status'] ?? null);

        return is_string($message) ? mb_substr('Moneroo : '.$message, 0, 250) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function metadata(): array
    {
        $metadata = $this->body['metadata'] ?? null;

        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        return is_array($metadata) ? $metadata : [];
    }
}
