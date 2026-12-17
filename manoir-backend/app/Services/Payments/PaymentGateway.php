<?php

namespace App\Services\Payments;

use App\Models\Payment;

/**
 * Prestataire de paiement en ligne (Moneroo, FedaPay, KkiaPay, FeexPay).
 *
 * PaymentService porte les regles communes ; chaque prestataire ne fait que
 * dialoguer avec son API.
 */
interface PaymentGateway
{
    /** Nom stocke dans `payments.provider`. */
    public function name(): string;

    public function isConfigured(): bool;

    public function isSandbox(): bool;

    /**
     * Le resultat annonce par le navigateur est-il retenu sans verification ?
     * Uniquement pour la fenetre de test FeexPay, qui simule le paiement.
     */
    public function trustsWidgetResult(): bool;

    /**
     * La transaction est-elle creee par le serveur avant l'ouverture de la
     * fenetre ? Sa reference est alors connue d'avance : celle annoncee par
     * le navigateur est ignoree, et un refus peut etre retente sur elle.
     */
    public function opensTransactionServerSide(): bool;

    /** Duree pendant laquelle une tentative non aboutie est reproposee. */
    public function attemptLifetimeMinutes(): int;

    /**
     * Cree la transaction chez le prestataire et renvoie sa reference, ou null
     * si c'est le navigateur qui la cree.
     *
     * @throws PaymentException
     */
    public function openTransaction(Payment $payment): ?string;

    /**
     * Informations dont le navigateur a besoin pour ouvrir la fenetre.
     *
     * @return array<string, mixed>
     */
    public function checkoutConfig(Payment $payment): array;

    public function verifyTransaction(string $reference): ProviderTransaction;
}
