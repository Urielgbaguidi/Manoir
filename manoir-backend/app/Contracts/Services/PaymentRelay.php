<?php

declare(strict_types=1);

namespace App\Contracts\Services;

use App\Models\Payment;
use App\Services\Payments\PaymentException;

/**
 * Relais entre la fenetre de paiement (navigateur) et le prestataire : la cle
 * reste sur le serveur, qui impose le montant, la devise et la reference.
 *
 * @phpstan-type RelayAnswer array{status: int, body: array<array-key, mixed>}
 */
interface PaymentRelay
{
    /** Operations que la fenetre peut demander. */
    public const OPERATIONS = ['mobile', 'card', 'bmo', 'bmo-confirm', 'bmo-cancel'];

    /**
     * @param  value-of<self::OPERATIONS>  $operation
     * @param  array<string, mixed>  $input  corps envoye par la fenetre
     * @return RelayAnswer
     *
     * @throws PaymentException
     */
    public function send(Payment $payment, string $operation, array $input): array;

    /**
     * Statut d'une transaction de CE paiement : un client ne lit pas celle d'un autre.
     *
     * @return RelayAnswer
     *
     * @throws PaymentException
     */
    public function status(Payment $payment, string $reference): array;
}
