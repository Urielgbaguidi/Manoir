<?php

namespace App\Services\Payments;

/**
 * Transaction lue chez un prestataire, sous une forme commune.
 */
interface ProviderTransaction
{
    /** Le prestataire a repondu (meme pour dire « inconnue »). */
    public function reachedProvider(): bool;

    public function found(): bool;

    /**
     * SUCCESSFUL, FAILED (definitif), DECLINED (refuse, mais le
     * client peut retenter sur le meme paiement), ABANDONED (annulee par le
     * client avant de payer : pas un echec) ou PENDING. Null si introuvable.
     */
    public function status(): ?string;

    public function amount(): ?int;

    /** Notre reference (`payments.transaction_id`), si le prestataire la renvoie. */
    public function paymentReference(): ?string;

    /** Operateur utilise, sous le code de PaymentChannel. */
    public function channel(): ?string;

    public function failureMessage(): ?string;
}
