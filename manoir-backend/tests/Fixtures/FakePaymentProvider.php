<?php

namespace Tests\Fixtures;

use App\Contracts\Services\PaymentProvider;
use App\Exceptions\NotificationMustBeSigned;
use App\Models\Payment;
use App\Services\Payments\PaymentException;
use App\Services\Payments\ProviderTransaction;
use Closure;

/**
 * Prestataire de test : le test choisit ce qu'il est et ce qu'il repond.
 *
 * Un envoi (webhook) est accepte avec l'en-tete `x-signature: valide` ; son
 * corps JSON est la notification elle-meme, ou `null` pour un envoi sans rapport.
 *
 * @phpstan-import-type PaymentNotification from PaymentProvider
 */
final class FakePaymentProvider implements PaymentProvider
{
    /** @var array<string, ProviderTransaction|Closure(): ProviderTransaction> */
    private array $transactions = [];

    /** @var list<string> transactions relues, dans l'ordre */
    public array $verified = [];

    /** Nombre de transactions ouvertes par le serveur (tx-1, tx-2...). */
    public int $opened = 0;

    public bool $refusesToOpen = false;

    public bool $testMoney = false;

    public function __construct(
        private readonly string $name,
        private readonly bool $serverSide = false,
        private readonly bool $trustsWidget = false,
        private readonly bool $alwaysReturnsReference = false,
    ) {}

    /**
     * Corps d'un envoi signe, tel que readNotification() le rend.
     *
     * @param  array<string, mixed>  $overrides
     * @return PaymentNotification
     */
    public static function notification(string $transaction, array $overrides = []): array
    {
        return [
            'transaction' => $transaction,
            'payment_references' => [],
            'status' => null,
            'amount' => null,
            'channel' => null,
            'failure_message' => null,
            'delivery_id' => null,
            ...$overrides,
        ];
    }

    /** @param  ProviderTransaction|Closure(): ProviderTransaction  $transaction */
    public function answers(string $reference, ProviderTransaction|Closure $transaction): void
    {
        $this->transactions[$reference] = $transaction;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function usesTestMoney(): bool
    {
        return $this->testMoney;
    }

    public function trustsWidgetResult(): bool
    {
        return $this->trustsWidget;
    }

    public function opensTransactionServerSide(): bool
    {
        return $this->serverSide;
    }

    public function alwaysReturnsPaymentReference(): bool
    {
        return $this->alwaysReturnsReference;
    }

    public function attemptLifetimeMinutes(): int
    {
        return $this->serverSide ? 23 * 60 : 60;
    }

    public function openTransaction(Payment $payment): ?string
    {
        if ($this->refusesToOpen) {
            throw new PaymentException('Le service de paiement ne répond pas.', 502);
        }

        return $this->serverSide ? 'tx-'.(++$this->opened) : null;
    }

    public function checkoutConfig(Payment $payment): array
    {
        return ['transaction' => $payment->provider_reference, 'amount' => $payment->amount];
    }

    public function verifyTransaction(string $reference): ProviderTransaction
    {
        $this->verified[] = $reference;

        return value($this->transactions[$reference] ?? FakeTransaction::unknown());
    }

    public function readNotification(string $body, array $headers): ?array
    {
        if (($headers['x-signature'] ?? '') !== 'valide') {
            throw new NotificationMustBeSigned;
        }

        return json_decode($body, true);
    }
}
