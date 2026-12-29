<?php

namespace Tests\Fixtures;

use App\Services\Payments\ProviderTransaction;

/** Transaction telle qu'un prestataire la decrirait. */
final readonly class FakeTransaction implements ProviderTransaction
{
    public function __construct(
        private ?string $status = 'SUCCESSFUL',
        private ?int $amount = 30000,
        private ?string $paymentReference = null,
        private ?string $channel = null,
        private ?string $failureMessage = null,
        private bool $reached = true,
    ) {}

    /** Le prestataire a repondu qu'il ne connait pas cette transaction. */
    public static function unknown(): self
    {
        return new self(status: null);
    }

    public static function unreachable(): self
    {
        return new self(status: null, reached: false);
    }

    public function reachedProvider(): bool
    {
        return $this->reached;
    }

    public function found(): bool
    {
        return $this->status !== null;
    }

    public function status(): ?string
    {
        return $this->status;
    }

    public function amount(): ?int
    {
        return $this->amount;
    }

    public function paymentReference(): ?string
    {
        return $this->paymentReference;
    }

    public function channel(): ?string
    {
        return $this->channel;
    }

    public function failureMessage(): ?string
    {
        return $this->failureMessage;
    }
}
