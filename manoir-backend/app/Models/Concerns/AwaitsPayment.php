<?php

namespace App\Models\Concerns;

use App\Models\Payment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Attente du paiement, commune a une reservation et a une prolongation.
 *
 * VALIDEE_PAIEMENT_REQUIS -> le client envoie son paiement -> PAIEMENT_EN_COURS
 *   -> paye ;
 *   -> refuse : retour a VALIDEE_PAIEMENT_REQUIS ;
 *   -> sans reponse apres l'heure limite et la marge de confirmation : EXPIREE.
 *
 * Les dates sont retenues jusqu'a l'heure limite, et au-dela tant qu'un
 * paiement est en cours.
 *
 * @property string $status
 * @property Carbon|null $payment_deadline
 */
trait AwaitsPayment
{
    public const STATUS_AWAITING_PAYMENT = 'VALIDEE_PAIEMENT_REQUIS';

    /** Paiement envoye avant l'heure limite, reponse du prestataire attendue. */
    public const STATUS_PAYMENT_PROCESSING = 'PAIEMENT_EN_COURS';

    public const STATUS_EXPIRED = 'EXPIREE';

    /**
     * Apres l'heure limite, un prestataire en panne ne retient pas les dates plus
     * longtemps que cela.
     */
    public const MAX_WAIT_MINUTES = 30;

    /**
     * @param  Builder<static>  $query
     */
    abstract public function scopePaymentDeadlinePassed(Builder $query): void;

    abstract public function paymentDeadlinePassed(): bool;

    /**
     * Verrouille la ligne dont depend la demande (appartement ou reservation).
     * Changer un statut y pose de toute facon un verrou (cle etrangere) : la
     * prendre d'abord, comme le webhook et l'administration, evite un
     * interblocage.
     */
    abstract protected function lockParent(): void;

    /**
     * Valeurs enregistrees a l'expiration.
     *
     * @return array<string, mixed>
     */
    protected static function expiredAttributes(): array
    {
        return ['status' => self::STATUS_EXPIRED];
    }

    /** Minutes laissees au prestataire, apres l'heure limite, pour confirmer. */
    public static function confirmationMinutes(): int
    {
        return (int) config('booking.payment_confirmation_minutes');
    }

    /** Le client peut encore lancer un paiement. */
    public function isPayable(): bool
    {
        return in_array($this->status, [self::STATUS_AWAITING_PAYMENT, self::STATUS_PAYMENT_PROCESSING], true)
            && ! $this->paymentDeadlinePassed();
    }

    /**
     * Un paiement vient de partir, ou sa confirmation est attendue apres l'heure
     * limite : ni annulation ni refus tant que le prestataire n'a pas repondu.
     */
    public function isPaymentBeingConfirmed(): bool
    {
        if ($this->status !== self::STATUS_PAYMENT_PROCESSING) {
            return false;
        }

        $recently = now()->subMinutes(self::confirmationMinutes());

        return $this->paymentDeadlinePassed() || $this->payments()->underway()->get()->contains(
            fn (Payment $payment) => $payment->submittedAt()?->greaterThan($recently) === true
        );
    }

    /**
     * Dates retenues par un paiement attendu ou en cours.
     *
     * @param  Builder<static>  $query
     */
    public function scopeHoldingForPayment(Builder $query): void
    {
        $query->where(fn (Builder $query) => $query
            ->where('status', self::STATUS_PAYMENT_PROCESSING)
            ->orWhere(fn (Builder $query) => $query
                ->where('status', self::STATUS_AWAITING_PAYMENT)
                ->where(fn (Builder $query) => $query
                    ->whereNull('payment_deadline')
                    ->orWhere('payment_deadline', '>', now()))));
    }

    /**
     * Delai depasse sans paiement. Les paiements en cours n'y figurent qu'une
     * fois l'heure limite anterieure a `$processingCutoff`.
     *
     * @param  Builder<static>  $query
     */
    public function scopePaymentOverdue(Builder $query, Carbon $processingCutoff): void
    {
        $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->where('status', self::STATUS_AWAITING_PAYMENT)
                ->paymentDeadlinePassed())
            ->orWhere(fn (Builder $query) => $query
                ->where('status', self::STATUS_PAYMENT_PROCESSING)
                ->where('payment_deadline', '<=', $processingCutoff)));
    }

    /**
     * Expiration groupee, sans interroger le prestataire : un paiement en cours
     * est laisse a la tache planifiee, sauf passe la duree maximale.
     *
     * @param  Builder<static>  $query
     */
    protected static function expireOverdueIn(Builder $query): int
    {
        return DB::transaction(fn (): int => $query
            ->paymentOverdue(now()->subMinutes(self::MAX_WAIT_MINUTES))
            ->update(static::expiredAttributes()), attempts: 3);
    }

    /**
     * Fait expirer la demande si plus aucun paiement n'est attendu. Decide sous
     * verrou, sur l'etat relu en base : un webhook qui confirme au meme instant
     * passe soit avant (rien n'expire), soit apres (il voit la demande expiree).
     */
    public function markExpired(): bool
    {
        $expired = DB::transaction(function (): bool {
            $this->lockParent();
            $locked = static::query()->whereKey($this->getKey())->lockForUpdate()->firstOrFail();

            return $locked->paymentWaitIsOver()
                && static::query()
                    ->whereKey($locked->getKey())
                    ->where('status', $locked->status)
                    ->update(static::expiredAttributes()) === 1;
        }, attempts: 3);

        $this->refresh();

        return $expired;
    }

    /**
     * Plus rien a attendre : delai depasse et, si un paiement etait en cours, marge
     * de confirmation ecoulee puis statut reel relu chez le prestataire.
     */
    private function paymentWaitIsOver(): bool
    {
        if (! $this->paymentDeadlinePassed()) {
            return false;
        }

        if ($this->status !== self::STATUS_PAYMENT_PROCESSING) {
            return $this->status === self::STATUS_AWAITING_PAYMENT;
        }

        if ($this->payment_deadline === null
            || $this->payment_deadline->lessThanOrEqualTo(now()->subMinutes(self::MAX_WAIT_MINUTES))) {
            return true;
        }

        $waitEnds = $this->payment_deadline->copy()->addMinutes(self::confirmationMinutes());

        return now()->greaterThanOrEqualTo($waitEnds) && ! $this->hasPaymentUncheckedSince($waitEnds);
    }

    /** Un paiement en cours, connu du prestataire, dont le statut n'a pas ete relu depuis. */
    private function hasPaymentUncheckedSince(Carbon $moment): bool
    {
        return $this->payments()
            ->underway()
            ->whereNotNull('provider_reference')
            ->where(fn (Builder $query) => $query
                ->whereNull('last_checked_at')
                ->orWhere('last_checked_at', '<', $moment))
            ->exists();
    }

    /**
     * Un paiement confirme maintenant par le prestataire compte-t-il, vu le
     * delai ? Toujours s'il etait en cours (dates retenues) ou a l'heure.
     */
    private function paymentIsOnTime(): bool
    {
        return $this->status === self::STATUS_PAYMENT_PROCESSING || $this->isPayable();
    }

    /**
     * Confirmation arrivee dans la marge alors que le site ignorait le paiement en
     * cours : les dates n'etaient plus retenues, il faut verifier qu'elles sont
     * encore libres.
     */
    private function paymentJustMissedDeadline(): bool
    {
        return in_array($this->status, [self::STATUS_AWAITING_PAYMENT, self::STATUS_EXPIRED], true)
            && $this->payment_deadline?->greaterThan(now()->subMinutes(self::confirmationMinutes())) === true;
    }
}
