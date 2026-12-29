<?php

declare(strict_types=1);

namespace App\Services\PaymentProviders;

use App\Contracts\Services\PaymentProvider;
use App\Models\Payment;

/**
 * Paiement sans prestataire : accepte des que le client a clique sur « Payer ».
 * Un paiement seulement prepare reste en attente.
 */
final readonly class LocalPaymentProvider implements PaymentProvider
{
    public function name(): string
    {
        return 'local';
    }

    public function usesTestMoney(): bool
    {
        return true;
    }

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
        return true;
    }

    public function attemptLifetimeMinutes(): int
    {
        return 60;
    }

    public function openTransaction(Payment $payment): string
    {
        return 'LOCAL-'.$payment->transaction_id;
    }

    /** Aucune fenetre a ouvrir : le site passe directement a la verification. */
    public function checkoutConfig(Payment $payment): array
    {
        return ['opens_window' => false];
    }

    public function verifyTransaction(string $reference): LocalTransaction
    {
        return new LocalTransaction(
            Payment::where('provider', $this->name())->where('provider_reference', $reference)->first()
        );
    }

    public function readNotification(string $body, array $headers): ?array
    {
        return null;
    }
}
