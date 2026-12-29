<?php

declare(strict_types=1);

namespace App\Contracts\Services;

use App\Exceptions\NotificationMustBeReadable;
use App\Exceptions\NotificationMustBeSigned;
use App\Models\Payment;
use App\Services\Payments\PaymentException;
use App\Services\Payments\ProviderTransaction;

/**
 * Prestataire de paiement en ligne.
 *
 * PaymentService porte les regles communes ; chaque prestataire ne fait que
 * dialoguer avec son API.
 *
 * Une notification designe la transaction qui a bouge chez le prestataire et
 * nos references de paiement (`payments.transaction_id`) qu'elle porte. Son
 * `status` (SUCCESSFUL, FAILED ou PENDING) n'est rempli que si l'envoi lui-meme
 * fait foi ; null, il faut relire la transaction.
 *
 * @phpstan-type PaymentNotification array{transaction: string, payment_references: list<string>, status: string|null, amount: int|null, channel: string|null, failure_message: string|null, delivery_id: string|null}
 */
interface PaymentProvider
{
    /** Nom stocke dans `payments.provider`. */
    public function name(): string;

    /** L'argent est-il fictif ? En production, aucun paiement n'est alors ouvert. */
    public function usesTestMoney(): bool;

    /**
     * Le resultat annonce par le navigateur est-il retenu sans verification ?
     * Uniquement pour une fenetre de test qui simule le paiement.
     */
    public function trustsWidgetResult(): bool;

    /**
     * La transaction est-elle creee par le serveur avant l'ouverture de la
     * fenetre ? Sa reference est alors connue d'avance : celle annoncee par
     * le navigateur est ignoree, et un refus peut etre retente sur elle.
     */
    public function opensTransactionServerSide(): bool;

    /**
     * Une transaction relue doit-elle porter notre reference ? Vrai quand le
     * navigateur la cree et que le prestataire la renvoie toujours : sans elle,
     * rien ne prouve que la transaction regle ce paiement.
     */
    public function alwaysReturnsPaymentReference(): bool;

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
     * Informations dont le navigateur a besoin pour ouvrir la fenetre. Jamais
     * de cle secrete.
     *
     * @return array<string, mixed>
     *
     * @throws PaymentException
     */
    public function checkoutConfig(Payment $payment): array;

    public function verifyTransaction(string $reference): ProviderTransaction;

    /**
     * Lit un envoi du prestataire (webhook). Null s'il ne concerne pas un
     * paiement de client.
     *
     * @param  string  $body  corps brut : c'est lui qui est signe
     * @param  array<string, string>  $headers  noms en minuscules
     * @return PaymentNotification|null
     *
     * @throws NotificationMustBeSigned
     * @throws NotificationMustBeReadable
     */
    public function readNotification(string $body, array $headers): ?array;
}
