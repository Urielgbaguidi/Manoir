<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\StayExtension;
use App\Models\StayVoucher;
use App\Models\User;
use App\Services\Auth\SecurityLogger;
use App\Services\GoogleCalendarWriter;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Point UNIQUE de gestion des paiements en ligne.
 *
 * Le client paie dans la fenetre ou sur la page officielle du prestataire
 * (voir PaymentGateways). Le navigateur ne decide de rien : il ne
 * transmet, au plus, que la reference de la transaction.
 *
 * - initiate*()            : prepare une tentative (montant, reference unique,
 *                            cle d'idempotence) et la configuration du SDK ;
 * - confirm() / refresh()  : verifient la transaction aupres du prestataire ;
 * - applyProviderStatus()  : seule methode qui fait passer un paiement a
 *                            l'etat final. Idempotente : un meme statut
 *                            applique deux fois ne produit qu'un seul Bon de
 *                            Sejour. Les webhooks y menent aussi
 *                            (handleProviderEvent() pour Moneroo et FedaPay,
 *                            handleProviderNotification() pour FeexPay).
 *
 * Le statut n'est JAMAIS deduit du navigateur. Seule exception : le SDK FeexPay
 * en SANDBOX, qui simule le paiement (test uniquement).
 */
class PaymentService
{
    private const BEING_CONFIRMED_MESSAGE = 'Votre paiement est en cours de confirmation. Vos dates restent réservées en attendant la réponse.';

    /** Anomalies qui interdisent de reproposer une tentative. */
    private const MISMATCH_STATUSES = ['AMOUNT_MISMATCH', 'REFERENCE_MISMATCH', 'REFERENCE_MISSING'];

    public function __construct(
        private readonly PaymentGateways $gateways,
        private readonly SecurityLogger $securityLogger,
        private readonly RequestMailer $mailer,
        private readonly GoogleCalendarWriter $calendar,
        private readonly ProductionPaymentCheck $productionCheck,
    ) {}

    public function isSandbox(): bool
    {
        return $this->gateways->current()->isSandbox();
    }

    /** Prestataire des nouveaux paiements (PAYMENT_PROVIDER). */
    public function providerName(): string
    {
        return $this->gateways->current()->name();
    }

    /**
     * Le paiement en ligne peut etre propose (cles du prestataire renseignees,
     * et mode reel en production).
     */
    public function isAvailable(): bool
    {
        return $this->canOpenPayments($this->gateways->current());
    }

    /**
     * @throws PaymentException
     */
    public function initiateForReservation(Reservation $reservation, User $user): Payment
    {
        $this->ensureProviderReady($this->gateways->current());

        if ($paid = $this->settleStartedAttempts($reservation->payments()->whereNull('stay_extension_id'))) {
            return $paid;
        }

        return $this->openAtProvider(DB::transaction(function () use ($reservation) {
            /** @var Reservation $locked */
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPayable()) {
                throw new PaymentException(match ($locked->status) {
                    Reservation::STATUS_PAYMENT_PROCESSING => self::BEING_CONFIRMED_MESSAGE,
                    'EN_ATTENTE' => 'Votre demande n\'a pas encore été validée par l\'administration : le paiement sera ouvert après validation.',
                    Reservation::STATUS_AWAITING_PAYMENT,
                    Reservation::STATUS_EXPIRED => 'Le délai de paiement a expiré. Faites une nouvelle demande.',
                    'SEJOUR_PAYE', 'CONFIRMEE' => 'Ce séjour est déjà payé.',
                    default => 'Cette réservation ne peut pas être payée.',
                });
            }

            $amount = $locked->amountDue();

            if ($amount <= 0) {
                throw new PaymentException('Ce séjour est déjà intégralement réglé.');
            }

            $locked->loadMissing('room');
            if ($locked->room && ! $locked->room->isAvailableForDates(
                $locked->check_in->toDateString(),
                $locked->check_out->toDateString(),
                $locked->id
            )) {
                throw new PaymentException('Cet appartement n\'est plus disponible sur ces dates. Aucun paiement n\'a été engagé.');
            }

            return $this->reusablePendingAttempt($locked->payments()->whereNull('stay_extension_id'), $amount)
                ?? $this->createAttempt($locked, null, Payment::TYPE_STAY, $amount);
        }, attempts: 3));
    }

    /**
     * @throws PaymentException
     */
    public function initiateForExtension(StayExtension $extension, User $user): Payment
    {
        $this->ensureProviderReady($this->gateways->current());

        if ($paid = $this->settleStartedAttempts($extension->payments())) {
            return $paid;
        }

        return $this->openAtProvider(DB::transaction(function () use ($extension) {
            /** @var StayExtension $locked */
            $locked = StayExtension::whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if (! $locked->isPayable()) {
                throw new PaymentException(match ($locked->status) {
                    StayExtension::STATUS_PAYMENT_PROCESSING => self::BEING_CONFIRMED_MESSAGE,
                    StayExtension::STATUS_PENDING => 'Votre demande de prolongation doit d\'abord être validée par l\'administration.',
                    StayExtension::STATUS_PAID => 'Cette prolongation est déjà payée.',
                    StayExtension::STATUS_AWAITING_PAYMENT,
                    StayExtension::STATUS_EXPIRED => 'Le délai de paiement de cette prolongation a expiré.',
                    default => 'Cette prolongation ne peut pas être payée.',
                });
            }

            // L'equipe a pu louer ces nuits au telephone depuis la validation.
            $reservation = $locked->reservation;
            if ($reservation->room && ! $reservation->room->isAvailableForDates(
                $locked->previous_check_out->toDateString(),
                $locked->requested_check_out->toDateString(),
                $reservation->id
            )) {
                throw new PaymentException('L\'appartement n\'est plus disponible sur ces nuits. Aucun paiement n\'a été engagé.');
            }

            return $this->reusablePendingAttempt($locked->payments(), (int) $locked->amount)
                ?? $this->createAttempt($reservation, $locked, Payment::TYPE_EXTENSION, (int) $locked->amount);
        }, attempts: 3));
    }

    /**
     * Ouvre la transaction chez le prestataire quand c'est au serveur de le
     * faire. Hors transaction SQL : un appel reseau ne doit pas garder de verrou
     * sur la reservation. Deux onglets qui preparent le meme paiement ne
     * creent qu'une seule transaction.
     *
     * @throws PaymentException
     */
    private function openAtProvider(Payment $payment): Payment
    {
        $gateway = $this->gateways->for($payment->provider);

        if (! $gateway?->opensTransactionServerSide() || $payment->isFinal() || $payment->provider_reference) {
            return $payment;
        }

        try {
            return Cache::lock("payment-open:{$payment->id}", 90)->block(30, function () use ($gateway, $payment): Payment {
                $payment->refresh();

                if (! $payment->provider_reference) {
                    $payment->forceFill(['provider_reference' => $gateway->openTransaction($payment)])->save();
                }

                return $payment;
            });
        } catch (LockTimeoutException) {
            throw new PaymentException('Le paiement est déjà en cours de préparation. Réessayez dans un instant.', 503);
        }
    }

    /**
     * Ce dont le navigateur a besoin pour ouvrir la fenetre du prestataire.
     *
     * @return array<string, mixed>
     */
    public function checkoutConfig(Payment $payment): array
    {
        return $this->gateways->for($payment->provider)?->checkoutConfig($payment) ?? [];
    }

    /**
     * Le SDK annonce une transaction : le serveur la verifie aupres de
     * FeexPay avant toute chose (statut, montant, reference du paiement).
     *
     * `$widgetOutcome` (success / failed) n'est utilise qu'en SANDBOX, quand
     * FeexPay ne connait pas la transaction : le SDK officiel simule alors le
     * Mobile Money. Une carte y cree une vraie transaction, verifiee comme en LIVE.
     *
     * `$widgetNetwork` : reseau renvoye par la fenetre FeexPay. Le statut lu
     * chez le prestataire reste prioritaire quand il precise le moyen.
     *
     * @throws PaymentException
     */
    public function confirm(Payment $payment, string $transactionId, ?string $widgetOutcome = null, ?string $widgetNetwork = null): Payment
    {
        $channel = PaymentChannel::normalize($widgetNetwork);

        // Deja conclu (webhook plus rapide que le navigateur) : on complete
        // seulement un moyen de paiement inconnu.
        if ($channel !== null && ($payment->channel === null || ! $payment->isFinal())) {
            $payment->forceFill(['channel' => $channel])->save();
        }

        if ($payment->isFinal()) {
            return $payment;
        }

        $gateway = $this->gateways->for($payment->provider)
            ?? throw new PaymentException('Ce paiement ne peut pas être confirmé.');

        // Transaction ouverte par le serveur : sa reference est deja connue,
        // celle annoncee par le navigateur est ignoree.
        if ($gateway->opensTransactionServerSide()) {
            return $this->verifyReturn($payment, $widgetOutcome === 'failed');
        }

        $this->ensureProviderReady($gateway);

        $transaction = $gateway->verifyTransaction($transactionId);

        if (! $transaction->found()) {
            if ($gateway->trustsWidgetResult()) {
                return $this->confirmFromWidget($payment, $transactionId, $widgetOutcome);
            }

            // Transaction inconnue de FeexPay (ou FeexPay injoignable) : le
            // paiement reste en attente, rien n'est valide.
            if ($transaction->reachedProvider()) {
                $this->securityLogger->warning('payment.unknown_transaction', ['payment_id' => $payment->id]);
                $payment->forceFill(['last_checked_at' => now()])->save();
            }

            return $payment->fresh();
        }

        $state = $transaction->paymentReference();
        if ($state !== null && $state !== $payment->transaction_id) {
            $this->securityLogger->warning('payment.foreign_transaction_rejected', ['payment_id' => $payment->id]);

            throw new PaymentException('Cette transaction ne correspond pas a ce paiement.', 422);
        }

        try {
            $payment->forceFill([
                'provider_reference' => $transactionId,
                'channel' => $transaction->channel() ?? $payment->channel,
                'last_checked_at' => now(),
            ])->save();
        } catch (UniqueConstraintViolationException) {
            // Une meme transaction ne peut regler qu'un seul paiement.
            $this->securityLogger->warning('payment.reference_already_used', ['payment_id' => $payment->id]);

            throw new PaymentException('Cette transaction a déjà été utilisée.', 409);
        }

        $this->reopen($payment);

        // Transaction creee mais pas conclue : elle retient les dates. Sans effet
        // si l'heure limite est deja passee.
        if ($transaction->status() === 'PENDING') {
            $this->recordSubmission($payment);
        }

        return $this->applyTransaction($payment->fresh(), $transaction);
    }

    /**
     * Le client revient du prestataire. `$abandoned` : il a annule ou quitte le
     * paiement avant la fin.
     *
     * Seule la reponse du prestataire fait echouer un paiement. Un client qui
     * quitte la page sans avoir soumis son paiement le laisse « en attente » :
     * il le reprend depuis le detail de sa reservation, sur la meme transaction.
     *
     * @throws PaymentException
     */
    public function verifyReturn(Payment $payment, bool $abandoned): Payment
    {
        if (! $abandoned) {
            // Nouvel essai apres un refus : le prestataire redonne l'etat.
            $this->reopen($payment);
        }

        return $this->refresh($payment->fresh());
    }

    /** Un essai refuse redevient « en attente ». Sans effet sur un etat definitif. */
    private function reopen(Payment $payment): void
    {
        Payment::whereKey($payment->id)->open()->where('status', Payment::STATUS_FAILED)->update([
            'status' => Payment::STATUS_PENDING,
            'provider_status' => 'PENDING',
            'failure_reason' => null,
        ]);
    }

    /**
     * Nouvelle verification d'un paiement dont la transaction est connue.
     */
    public function refresh(Payment $payment): Payment
    {
        $gateway = $this->gateways->for($payment->provider);

        // Paiements finalises, anciens prestataires, ou transaction pas encore annoncee.
        if ($payment->isFinal() || ! $gateway || ! $payment->provider_reference) {
            return $payment;
        }

        $this->ensureProviderReady($gateway);

        return $this->applyVerified($payment, $gateway->verifyTransaction($payment->provider_reference));
    }

    /**
     * Evenement recu du prestataire (webhook) : il signale seulement qu'une
     * transaction a bouge. Son statut est relu a la source avant d'etre
     * applique. Null si elle ne concerne aucun paiement du site.
     *
     * `$paymentReference` : notre reference annoncee par l'evenement. Elle sert
     * quand la transaction est creee dans le navigateur et que l'evenement
     * arrive avant le retour du client (ou sans lui).
     *
     * @throws PaymentException si le prestataire ne peut pas etre interroge
     */
    public function handleProviderEvent(string $provider, string $reference, ?string $paymentReference = null): ?Payment
    {
        $payment = Payment::where('provider', $provider)->where('provider_reference', $reference)->first()
            ?? ($paymentReference ? Payment::where('provider', $provider)->where('transaction_id', $paymentReference)->first() : null);
        $gateway = $this->gateways->for($provider);

        if (! $payment || ! $gateway) {
            return null;
        }

        $isOtherTransaction = $payment->provider_reference !== $reference;

        if ($payment->isFinal() && ! $isOtherTransaction) {
            return $payment;
        }

        $this->ensureProviderReady($gateway);
        $transaction = $gateway->verifyTransaction($reference);

        if (! $transaction->reachedProvider()) {
            throw new PaymentException('Le prestataire de paiement ne répond pas.', 503);
        }

        if ($isOtherTransaction && ! $this->attachTransaction($payment, $reference, $transaction)) {
            return $payment;
        }

        // Reponse rapide au prestataire : agenda et mails partent ensuite.
        return $this->applyVerified($payment, $transaction, deferSideEffects: true);
    }

    /**
     * Rattache a un paiement une transaction creee dans le navigateur et
     * signalee par le prestataire. Elle doit porter la reference de CE paiement.
     */
    private function attachTransaction(Payment $payment, string $reference, ProviderTransaction $transaction): bool
    {
        if (! $transaction->found() || $transaction->paymentReference() !== $payment->transaction_id) {
            $this->securityLogger->warning('payment.foreign_transaction_rejected', ['payment_id' => $payment->id]);

            return false;
        }

        $succeeded = $transaction->status() === 'SUCCESSFUL';

        if ($payment->isFinal()) {
            if ($succeeded) {
                // Le client a paye deux fois : a l'administration de rembourser.
                $this->securityLogger->warning('payment.duplicate_transaction', [
                    'payment_id' => $payment->id,
                    'transaction' => $reference,
                ]);
            }

            return false;
        }

        // Un nouvel essai ne remplace la transaction suivie que s'il a abouti.
        if ($payment->provider_reference !== null && ! $succeeded) {
            return false;
        }

        try {
            $payment->forceFill(['provider_reference' => $reference])->save();
        } catch (UniqueConstraintViolationException) {
            return false;
        }

        return true;
    }

    /**
     * Applique une transaction relue chez le prestataire, apres avoir verifie
     * qu'elle porte bien la reference de ce paiement.
     */
    private function applyVerified(Payment $payment, ProviderTransaction $transaction, bool $deferSideEffects = false): Payment
    {
        $payment->forceFill(array_filter([
            // Un prestataire injoignable n'a rien verifie.
            'last_checked_at' => $transaction->reachedProvider() ? now() : null,
            'channel' => $transaction->channel(),
        ]))->save();

        if (! $transaction->found()) {
            return $payment->fresh();
        }

        // La transaction doit porter la reference de CE paiement.
        $state = $transaction->paymentReference();
        if ($state !== null && $state !== $payment->transaction_id) {
            $this->securityLogger->warning('payment.foreign_transaction_rejected', ['payment_id' => $payment->id]);
            $payment->forceFill(['provider_status' => 'REFERENCE_MISMATCH'])->save();

            return $payment->fresh();
        }

        return $this->applyTransaction($payment->fresh(), $transaction, $deferSideEffects);
    }

    /**
     * Point d'entree du webhook FeexPay (`transaction.successful` /
     * `transaction.failed`).
     *
     * Le webhook peut arriver avant le retour du navigateur : la reference
     * FeexPay n'est alors pas encore enregistree. On retrouve donc le paiement
     * par `callback_info` (notre `transaction_id`), puis on rattache la
     * reference avant d'appliquer le statut.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleProviderNotification(string $reference, string $status, array $payload = []): ?Payment
    {
        $payment = $this->findPaymentForNotification($reference, $payload);

        if (! $payment) {
            Log::warning('Notification de paiement pour une transaction inconnue', [
                'reference' => $reference,
                'callback_info' => $payload['callback_info'] ?? null,
            ]);

            return null;
        }

        // Rappel d'une transaction deja encaissee : rien a faire.
        if ($payment->isReceived() && $payment->provider_reference === $reference) {
            return $payment;
        }

        $status = FeexPayTransaction::normalizeStatus($status);
        $succeeded = $status === 'SUCCESSFUL';

        // Le succes doit designer CE paiement : la reference FeexPay seule a pu
        // etre annoncee par n'importe quel navigateur.
        if ($succeeded && ! in_array($payment->transaction_id, $this->paymentReferenceCandidates($payload), true)) {
            return $this->holdForReview($payment, $reference);
        }

        if ($payment->provider_reference !== $reference) {
            // Un autre essai du client ne remplace la transaction suivie que s'il a abouti.
            if ($payment->provider_reference !== null && ! $succeeded) {
                return $payment;
            }

            try {
                $attached = Payment::whereKey($payment->id)
                    ->whereNotIn('status', [Payment::STATUS_SUCCESS, Payment::STATUS_TO_REFUND])
                    ->update(array_filter([
                        'provider_reference' => $reference,
                        'channel' => $this->channelFromNotification($payload),
                        'last_checked_at' => now(),
                    ]));
            } catch (UniqueConstraintViolationException) {
                // Une meme transaction ne peut regler qu'un seul paiement.
                $this->securityLogger->warning('payment.reference_already_used', ['payment_id' => $payment->id]);

                if ($succeeded) {
                    $this->reportToAdmins($payment, $reference, 'Un paiement réussi est déjà rattaché à une autre réservation. Vérifiez cette transaction chez le prestataire.');
                }

                return null;
            }

            if ($attached === 0) {
                if ($succeeded) {
                    $this->securityLogger->warning('payment.duplicate_transaction', ['payment_id' => $payment->id, 'transaction' => $reference]);
                    $this->reportToAdmins($payment, $reference, 'Le client a payé une seconde fois. Ce second paiement est à rembourser directement avec le client.');
                }

                return $payment;
            }
        }

        // Un succes sans montant n'est pas une preuve de paiement.
        if ($status === 'SUCCESSFUL' && ! $this->notificationAmountIsPresent($payload)) {
            $this->securityLogger->warning('payment.amount_missing', ['payment_id' => $payment->id]);

            return $payment->fresh();
        }

        $reason = isset($payload['reason']) && is_string($payload['reason']) ? $payload['reason'] : null;

        // Le webhook doit repondre vite (15 s chez FeexPay) : les effets de
        // bord (agenda, mails) partent apres la reponse.
        return $this->applyProviderStatus($payment->fresh(), $status, $reason, $payload, deferSideEffects: true);
    }

    /**
     * Retrouve le paiement vise par un webhook.
     *
     * 1. par `callback_info` / `custom_id` (notre `transaction_id`), qui le
     *    designe sans ambiguite, meme avant le retour du client ;
     * 2. par la reference FeexPay deja annoncee par le navigateur.
     *
     * @param  array<string, mixed>  $payload
     */
    private function findPaymentForNotification(string $reference, array $payload): ?Payment
    {
        $candidates = $this->paymentReferenceCandidates($payload);

        return Payment::whereIn('transaction_id', $candidates)->first()
            ?? Payment::where('provider_reference', $reference)->first();
    }

    /**
     * References internes portees par le payload FeexPay.
     *
     * `callback_info` peut etre un objet, un JSON serialise en chaine, ou une
     * chaine simple selon le canal et la version de l'API.
     *
     * @param  array<string, mixed>  $payload
     * @return array<int, string>
     */
    private function paymentReferenceCandidates(array $payload): array
    {
        $candidates = [];
        $callbackInfo = $payload['callback_info'] ?? null;

        if (is_string($callbackInfo)) {
            $decoded = json_decode($callbackInfo, true);

            if (is_array($decoded)) {
                $callbackInfo = $decoded;
            } elseif (is_string($decoded) && trim($decoded) !== '') {
                $candidates[] = trim($decoded);
            } elseif (trim($callbackInfo) !== '') {
                $candidates[] = trim($callbackInfo);
            }
        }

        if (is_array($callbackInfo)) {
            foreach ([FeexPayClient::PAYMENT_REFERENCE_KEY, 'custom_id', 'order_id', 'transaction_id'] as $key) {
                $value = $callbackInfo[$key] ?? null;

                if (is_string($value) && trim($value) !== '') {
                    $candidates[] = trim($value);
                }
            }
        }

        foreach (['custom_id', 'order_id'] as $key) {
            $value = $payload[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $candidates[] = trim($value);
            }
        }

        // Dernier recours : la description du paiement contient notre reference.
        $description = $payload['description'] ?? null;
        if (is_string($description) && preg_match('/\b(MANOIR[A-Z0-9]+)\b/', $description, $matches) === 1) {
            $candidates[] = $matches[1];
        }

        return array_values(array_unique($candidates));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function notificationAmountIsPresent(array $payload): bool
    {
        return isset($payload['amount']) && is_numeric($payload['amount']);
    }

    private function normalizeProviderStatus(string $status): string
    {
        $status = strtoupper(trim($status));

        return $status === 'SUCCESS' ? 'SUCCESSFUL' : $status;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function channelFromNotification(array $payload): ?string
    {
        foreach (['reseau', 'network', 'operator', 'payment_method'] as $key) {
            $channel = PaymentChannel::normalize($payload[$key] ?? null);

            if ($channel !== null) {
                return $channel;
            }
        }

        $description = $payload['description'] ?? null;
        if (is_string($description) && str_starts_with(strtolower($description), 'paiement par carte')) {
            return 'card';
        }

        return null;
    }

    /**
     * Applique un statut du prestataire (normalise : SUCCESSFUL, FAILED, PENDING).
     * Idempotent : sans effet sur un paiement deja finalise ; un seul Bon de
     * Sejour par paiement (contraintes d'unicite en base sur le paiement et
     * la reference de transaction).
     *
     * @param  array<string, mixed>  $providerPayload
     */
    public function applyProviderStatus(
        Payment $payment,
        string $providerStatus,
        ?string $reason = null,
        array $providerPayload = [],
        bool $deferSideEffects = false,
    ): Payment {
        $providerStatus = $this->normalizeProviderStatus($providerStatus);

        if ($providerStatus === 'PENDING') {
            // Un essai refuse ou annule reste en echec : seul un retour du
            // client (reopen()) ou un paiement accepte le change.
            Payment::whereKey($payment->id)
                ->where('status', Payment::STATUS_PENDING)
                ->update(['provider_status' => 'PENDING']);

            return $payment->fresh();
        }

        $justReceived = false;

        try {
            $justReceived = $this->underLock($payment, function (Payment $locked, ?Room $room) use ($providerStatus, $reason, $providerPayload): bool {
                // Un echec est definitif, sauf si le prestataire annonce ensuite
                // un succes : l'argent est alors bien arrive.
                if ($locked->isReceived() || ($locked->isFinal() && $providerStatus !== 'SUCCESSFUL')) {
                    return false;
                }

                if ($providerStatus !== 'SUCCESSFUL') {
                    $locked->forceFill([
                        'status' => Payment::STATUS_FAILED,
                        'provider_status' => $providerStatus,
                        'failure_reason' => $reason ?: 'Paiement refusé ou annulé.',
                    ])->save();
                    $this->stopProcessing($locked);

                    return false;
                }

                if (! $this->amountMatches($locked, $providerPayload)) {
                    $this->securityLogger->warning('payment.amount_mismatch', [
                        'payment_id' => $locked->id,
                        'expected' => $locked->amount,
                        'received' => $providerPayload['amount'] ?? null,
                    ]);
                    $locked->forceFill(['provider_status' => 'AMOUNT_MISMATCH'])->save();

                    return false;
                }

                $this->finalizeReceived($locked, $room);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            // Deux confirmations simultanees : l'autre a deja emis le bon.
            return $payment->fresh();
        }

        $payment = $payment->fresh(['reservation.user', 'reservation.room', 'reservation.stayVoucher', 'stayExtension', 'voucher']);

        if ($justReceived) {
            $sideEffects = fn () => $payment->status === Payment::STATUS_TO_REFUND
                ? $this->afterUnusablePayment($payment)
                : $this->afterSuccess($payment);

            $deferSideEffects ? defer($sideEffects) : $sideEffects();
        }

        return $payment;
    }

    /**
     * SANDBOX : le SDK officiel simule le paiement sans appeler FeexPay ; le
     * resultat qu'il annonce est retenu tel quel. Le paiement est marque
     * comme non verifie.
     *
     * @throws PaymentException
     */
    private function confirmFromWidget(Payment $payment, string $transactionId, ?string $widgetOutcome): Payment
    {
        // Le SDK de test renvoie toujours la meme reference factice : deja
        // prise, elle est rendue unique pour ce paiement.
        $reference = $transactionId;
        if (Payment::where('provider_reference', $reference)->whereKeyNot($payment->id)->exists()) {
            $reference = mb_substr($transactionId.'-'.$payment->transaction_id, 0, 190);
        }

        try {
            $payment->forceFill([
                'provider_reference' => $reference,
                'last_checked_at' => now(),
                'metadata' => array_merge((array) $payment->metadata, ['unverified_widget_result' => 'SANDBOX']),
            ])->save();
        } catch (UniqueConstraintViolationException) {
            throw new PaymentException('Cette transaction a déjà été utilisée.', 409);
        }

        Log::warning('FeexPay SANDBOX : resultat du SDK retenu sans verification serveur', [
            'payment_id' => $payment->id,
            'outcome' => $widgetOutcome,
        ]);

        return match ($widgetOutcome) {
            'success' => $this->applyProviderStatus($payment->fresh(), 'SUCCESSFUL', null, ['amount' => $payment->amount]),
            'failed' => $this->applyProviderStatus($payment->fresh(), 'FAILED', 'Paiement refusé (SDK FeexPay, sandbox).'),
            default => $payment->fresh(),
        };
    }

    /**
     * Applique le resultat d'une verification. Un succes exige un montant
     * connu et au moins egal au montant du.
     */
    private function applyTransaction(Payment $payment, ProviderTransaction $transaction, bool $deferSideEffects = false): Payment
    {
        $status = $transaction->status();

        // La transaction FeexPay est creee par le navigateur : sans notre
        // reference, rien ne prouve qu'elle regle ce paiement. (KkiaPay ne la
        // renvoie pas toujours ; les autres sont ouvertes par le serveur.)
        if ($status === 'SUCCESSFUL'
            && $transaction instanceof FeexPayTransaction
            && $transaction->paymentReference() === null) {
            return $this->holdForReview($payment, (string) $payment->provider_reference);
        }

        if ($status === 'SUCCESSFUL' && $transaction->amount() === null) {
            $this->securityLogger->warning('payment.amount_missing', ['payment_id' => $payment->id]);

            return $payment;
        }

        return match ($status) {
            'SUCCESSFUL' => $this->applyProviderStatus($payment, 'SUCCESSFUL', null, ['amount' => $transaction->amount()], $deferSideEffects),
            // DECLINED (refus ou annulation) : en echec, mais un nouvel essai
            // accepte sur la meme transaction confirmera encore le paiement.
            'FAILED', Payment::PROVIDER_DECLINED => $this->applyProviderStatus($payment, $status, $transaction->failureMessage()),
            Payment::PROVIDER_ABANDONED => $this->restartAttempt($payment),
            default => $this->applyProviderStatus($payment, 'PENDING'),
        };
    }

    /**
     * Succes que rien ne relie a ce paiement : il ne confirme pas le sejour, et
     * l'administration est prevenue. Un webhook qui porte notre reference peut
     * encore le confirmer.
     */
    private function holdForReview(Payment $payment, string $reference): Payment
    {
        Payment::whereKey($payment->id)->open()->update(['provider_status' => 'REFERENCE_MISSING']);
        $this->securityLogger->warning('payment.reference_missing', ['payment_id' => $payment->id, 'transaction' => $reference]);
        $this->reportToAdmins($payment, $reference, 'Un paiement est annoncé réussi, mais rien ne le relie à cette réservation. Le séjour n\'est pas confirmé. Vérifiez cette transaction chez le prestataire avant de répondre au client.');

        return $payment->fresh();
    }

    /** Previent l'administration, une seule fois par transaction. */
    private function reportToAdmins(Payment $payment, string $reference, string $explanation): void
    {
        $isNew = $this->underLock($payment, function (Payment $locked) use ($reference): bool {
            $metadata = (array) $locked->metadata;
            $reported = (array) ($metadata['reported_transactions'] ?? []);

            if (in_array($reference, $reported, true)) {
                return false;
            }

            return $locked->forceFill([
                'metadata' => [...$metadata, 'reported_transactions' => [...$reported, $reference]],
            ])->save();
        });

        if ($isNew) {
            $this->mailer->paymentToReview($payment, $reference, $explanation);
        }
    }

    /**
     * Transaction close par le client avant tout paiement (bouton « Annuler »
     * de la page Moneroo) : ce n'est pas un echec. Le paiement reste en attente
     * et le prochain clic sur « Payer » ouvre une nouvelle transaction.
     */
    private function restartAttempt(Payment $payment): Payment
    {
        Payment::whereKey($payment->id)->open()->update([
            'status' => Payment::STATUS_PENDING,
            'provider_status' => 'PENDING',
            'provider_reference' => null,
            'failure_reason' => null,
        ]);

        return $this->cancelSubmission($payment);
    }

    /**
     * Tentative encore vierge pour le meme montant : on la repropose plutot
     * que d'en creer une nouvelle (un double clic ou un rechargement ne doit
     * jamais produire deux paiements). Quand c'est le navigateur qui cree la
     * transaction (FeexPay, KkiaPay), une tentative deja lancee n'est reproposee
     * que si elle a ete refusee.
     *
     * @param  HasMany<Payment, *>  $payments
     */
    private function reusablePendingAttempt(HasMany $payments, int $amount): ?Payment
    {
        $gateway = $this->gateways->current();

        return (clone $payments)
            ->open()
            ->where('payment_method', 'widget')
            ->where('provider', $gateway->name())
            ->when(! $gateway->opensTransactionServerSide(), fn ($query) => $query->where(
                // Deja envoyee, elle peut encore aboutir : un nouvel essai a
                // besoin de sa propre reference.
                fn ($query) => $query
                    ->where(fn ($query) => $query->whereNull('provider_reference')->whereNull('metadata->submitted_at'))
                    ->orWhere('provider_status', Payment::PROVIDER_DECLINED)
            ))
            ->where(fn ($query) => $query->whereNull('provider_status')->orWhereNotIn('provider_status', self::MISMATCH_STATUSES))
            ->where('amount', $amount)
            ->where('created_at', '>', now()->subMinutes($gateway->attemptLifetimeMinutes()))
            ->latest()
            ->first();
    }

    /**
     * Tentatives deja lancees mais pas conclues (validation sur le telephone du
     * client, essai refuse) : leur statut est verifie avant d'en ouvrir une
     * autre, chez leur propre prestataire. Renvoie le paiement s'il a abouti
     * entre-temps.
     *
     * @param  HasMany<Payment, *>  $payments
     */
    private function settleStartedAttempts(HasMany $payments): ?Payment
    {
        $started = (clone $payments)
            ->open()
            ->whereNotNull('provider_reference')
            ->where('created_at', '>', now()->subDay())
            ->get();

        foreach ($started as $attempt) {
            // Prestataire abandonne depuis, sans cles ou reste en mode test : rien a verifier.
            $gateway = $this->gateways->for($attempt->provider);
            if (! $gateway || ! $this->canOpenPayments($gateway)) {
                continue;
            }

            $refreshed = $this->refresh($attempt);

            if ($refreshed->isReceived()) {
                return $refreshed;
            }
        }

        return null;
    }

    /**
     * Le client envoie son paiement. Avant l'heure limite seulement : la demande
     * passe « paiement en cours » et garde ses dates jusqu'a la reponse du
     * prestataire (voir AwaitsPayment).
     *
     * @throws PaymentException si elle n'est plus payable : rien ne doit partir
     */
    public function markSubmitted(Payment $payment): Payment
    {
        if (! $this->recordSubmission($payment)) {
            throw new PaymentException('Ce paiement ne peut plus être envoyé : le délai est dépassé ou la demande est close.');
        }

        return $payment->fresh();
    }

    private function recordSubmission(Payment $payment): bool
    {
        return $this->underLock($payment, function (Payment $locked): bool {
            [$reservation, $extension] = $this->lockDemand($locked);
            $demand = $extension ?? $reservation;

            if ($locked->isFinal() || ! $demand->isPayable()) {
                return false;
            }

            $locked->forceFill([
                'metadata' => array_merge((array) $locked->metadata, ['submitted_at' => now()->toIso8601String()]),
            ])->save();
            $demand->update(['status' => $demand::STATUS_PAYMENT_PROCESSING]);

            return true;
        });
    }

    /**
     * L'envoi n'a cree aucune transaction : la demande attend de nouveau son
     * paiement. Sans effet des qu'une transaction existe, seul le prestataire
     * peut alors dire ce qu'elle devient.
     */
    public function cancelSubmission(Payment $payment): Payment
    {
        $this->underLock($payment, function (Payment $locked): void {
            if ($locked->provider_reference !== null || $locked->isFinal()) {
                return;
            }

            $locked->forceFill(['metadata' => Arr::except((array) $locked->metadata, 'submitted_at')])->save();
            $this->stopProcessing($locked);
        });

        return $payment->fresh();
    }

    /** « Paiement en cours » redevient « paiement attendu » si plus aucun envoi n'est en cours. */
    private function stopProcessing(Payment $payment): void
    {
        [$reservation, $extension] = $this->lockDemand($payment);
        $demand = $extension ?? $reservation;

        if ($demand->status === $demand::STATUS_PAYMENT_PROCESSING && $demand->payments()->underway()->doesntExist()) {
            $demand->update(['status' => $demand::STATUS_AWAITING_PAYMENT]);
        }
    }

    /**
     * Verrouille la reservation, puis la prolongation que ce paiement regle
     * (null s'il regle le sejour). Toujours dans cet ordre.
     *
     * @return array{Reservation, StayExtension|null}
     */
    private function lockDemand(Payment $payment): array
    {
        $reservation = Reservation::whereKey($payment->reservation_id)->lockForUpdate()->firstOrFail();
        $extension = $payment->stay_extension_id
            ? StayExtension::whereKey($payment->stay_extension_id)->lockForUpdate()->firstOrFail()
            : null;

        return [$reservation, $extension];
    }

    /**
     * Verrouille l'appartement puis le paiement, dans le meme ordre que la
     * validation d'une demande : personne ne peut prendre les dates pendant que
     * le sort du paiement se decide.
     *
     * @template T
     *
     * @param  callable(Payment, ?Room): T  $action
     * @return T
     */
    private function underLock(Payment $payment, callable $action): mixed
    {
        // Lu avant la transaction : le verrou doit y preceder toute lecture.
        $roomId = Reservation::whereKey($payment->reservation_id)->value('room_id');

        return DB::transaction(function () use ($payment, $roomId, $action) {
            $room = Room::whereKey($roomId)->lockForUpdate()->first();

            return $action(Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail(), $room);
        }, attempts: 3);
    }

    /**
     * Interroge le prestataire sur les paiements envoyes recemment ou dont l'heure
     * limite vient de passer. Un client qui a paye mais perdu sa connexion garde
     * ainsi son sejour, meme sans webhook.
     */
    public function settlePendingPayments(): void
    {
        $since = now()->subMinutes(Reservation::MAX_WAIT_MINUTES);
        $justPassed = fn ($query) => $query->whereBetween('payment_deadline', [$since, now()]);

        $attempts = Payment::query()
            ->open()
            ->whereNotNull('provider_reference')
            ->where(fn ($query) => $query
                ->where('metadata->submitted_at', '>=', $since->toIso8601String())
                ->orWhere(fn ($query) => $query->whereNull('stay_extension_id')->whereHas('reservation', $justPassed))
                ->orWhereHas('stayExtension', $justPassed))
            ->get();

        foreach ($attempts as $attempt) {
            try {
                $this->refresh($attempt);
            } catch (\Throwable $exception) {
                // Un prestataire en panne ne doit pas bloquer les autres dossiers.
                Log::warning('Paiement non vérifié à l\'échéance : '.$exception->getMessage(), ['payment_id' => $attempt->id]);
            }
        }
    }

    private function createAttempt(Reservation $reservation, ?StayExtension $extension, string $type, int $amount): Payment
    {
        return Payment::create([
            'reservation_id' => $reservation->id,
            'stay_extension_id' => $extension?->id,
            'payment_method' => 'widget',
            'provider' => $this->gateways->current()->name(),
            // Reference lisible, unique et sans espace, transmise au
            // prestataire : elle relie la transaction a ce paiement.
            'transaction_id' => 'MANOIR'.$reservation->id.strtoupper(Str::random(10)),
            // Une cle = une tentative de paiement, conservee jusqu'a l'etat final.
            'idempotency_key' => (string) Str::uuid(),
            'payment_type' => $type,
            'status' => Payment::STATUS_PENDING,
            'amount' => $amount,
            'metadata' => ['initiated_at' => now()->toIso8601String()],
        ]);
    }

    /**
     * L'argent est encaisse. Il confirme le sejour (ou la prolongation) s'il
     * pouvait encore etre paye ; sinon rien n'est confirme et le paiement est a
     * rembourser.
     */
    private function finalizeReceived(Payment $payment, ?Room $room): void
    {
        [$reservation, $extension] = $this->lockDemand($payment);

        $accepted = $extension
            ? $extension->acceptsReceivedPayment($reservation, $room)
            : $reservation->acceptsReceivedPayment($room);

        if ($accepted) {
            $this->finalizeSuccess($payment, $reservation, $extension);

            return;
        }

        $payment->forceFill([
            'status' => Payment::STATUS_TO_REFUND,
            'provider_status' => 'SUCCESSFUL',
            'failure_reason' => null,
            'paid_at' => now(),
        ])->save();

        $this->securityLogger->warning('payment.received_for_inactive_reservation', [
            'payment_id' => $payment->id,
            'reservation_id' => $reservation->id,
            'reservation_status' => $reservation->status,
            'extension_status' => $extension?->status,
        ]);
    }

    private function finalizeSuccess(Payment $payment, Reservation $reservation, ?StayExtension $extension): void
    {
        $now = now();

        // Prolongation : la facture du sejour est mise a jour (montant cumule)
        // au lieu d'une nouvelle. La reservation est verrouillee : deux
        // prolongations ne peuvent pas l'ajuster en meme temps.
        $stayVoucher = $extension
            ? StayVoucher::where('reservation_id', $reservation->id)
                ->whereNull('stay_extension_id')
                ->lockForUpdate()
                ->first()
            : null;

        if ($extension && $stayVoucher) {
            $payment->forceFill([
                'status' => Payment::STATUS_SUCCESS,
                'provider_status' => 'SUCCESSFUL',
                'failure_reason' => null,
                'paid_at' => $now,
                'invoice_number' => $stayVoucher->number,
            ])->save();

            $stayVoucher->update(['amount' => (int) $stayVoucher->amount + (int) $extension->amount]);
            $this->extendStay($reservation, $extension, $now);

            return;
        }

        $voucherNumber = 'BS-'.$now->format('Y').'-'.str_pad((string) $payment->id, 6, '0', STR_PAD_LEFT);

        $payment->forceFill([
            'status' => Payment::STATUS_SUCCESS,
            'provider_status' => 'SUCCESSFUL',
            'failure_reason' => null,
            'paid_at' => $now,
            'invoice_number' => $voucherNumber,
        ])->save();

        StayVoucher::create([
            'payment_id' => $payment->id,
            'reservation_id' => $payment->reservation_id,
            'stay_extension_id' => $payment->stay_extension_id,
            'number' => $voucherNumber,
            'transaction_reference' => (string) $payment->provider_reference,
            'amount' => $payment->amount,
            'issued_at' => $now,
        ]);

        // Sejour paye sans facture (ancien parcours) : la prolongation garde
        // son propre bon.
        if ($extension) {
            $this->extendStay($reservation, $extension, $now);

            return;
        }

        $reservation->update([
            'status' => 'SEJOUR_PAYE',
            'paid_at' => $reservation->paid_at ?? $now,
            'stay_paid_at' => $now,
            'stay_invoice_number' => $voucherNumber,
        ]);
    }

    private function extendStay(Reservation $reservation, StayExtension $extension, Carbon $now): void
    {
        $extension->update([
            'status' => StayExtension::STATUS_PAID,
            'paid_at' => $now,
            'processed_at' => $now,
        ]);

        // Les nuits payees rejoignent le sejour. Cloture ce matin, au jour du
        // depart initial, il reprend : sinon elles ne seraient plus retenues.
        $reservation->forceFill([
            ...($reservation->status === 'LIBEREE' ? ['status' => 'SEJOUR_PAYE', 'released_at' => null] : []),
            'check_out' => $extension->requested_check_out,
            'stay_amount' => (int) $reservation->stay_amount + (int) $extension->amount,
            'total_price' => (int) $reservation->total_price + (int) $extension->amount,
            // L'evenement Google porte encore l'ancien depart.
            'google_synced_at' => null,
        ])->save();
    }

    /** Argent recu sans rien confirmer : le client et l'administration sont prevenus. */
    private function afterUnusablePayment(Payment $payment): void
    {
        $amount = number_format((int) $payment->amount, 0, ',', ' ');

        ReservationNotificationService::sendOnce(
            $payment->reservation,
            'payment_to_refund_'.$payment->id,
            "Votre paiement de {$amount} FCFA est arrivé alors que {$payment->refundReason()}. Il ne confirme pas votre séjour : l'équipe du Manoir vous contactera pour le remboursement."
        );

        $this->mailer->paymentToRefund($payment);
    }

    private function afterSuccess(Payment $payment): void
    {
        $reservation = $payment->reservation;
        $amount = number_format((int) $payment->amount, 0, ',', ' ');
        $isExtension = $payment->stay_extension_id !== null;

        // Le sejour paye (ou prolonge) doit apparaitre dans l'agenda de
        // l'appartement. Une panne de Google n'annule pas le paiement.
        $this->calendar->reporterApresReponse($reservation);

        ReservationNotificationService::sendOnce(
            $reservation,
            $isExtension ? 'extension_paid_'.$payment->stay_extension_id : 'stay_paid',
            $isExtension
                ? "Le paiement de {$amount} FCFA pour la prolongation de votre séjour #{$reservation->id} est confirmé. Votre nouveau départ est prévu le {$reservation->check_out->format('d/m/Y')}. Votre Bon de Séjour est disponible."
                : "Le paiement de {$amount} FCFA pour votre séjour #{$reservation->id} est confirmé. Votre Bon de Séjour est disponible dans votre espace client."
        );

        $this->mailer->paymentConfirmed($payment);
    }

    /**
     * Le montant renvoye par le prestataire, s'il est fourni, doit etre celui du
     * paiement : un statut « reussi » pour un autre montant n'est pas une
     * preuve de paiement.
     *
     * @param  array<string, mixed>  $payload
     */
    private function amountMatches(Payment $payment, array $payload): bool
    {
        if (! isset($payload['amount']) || ! is_numeric($payload['amount'])) {
            return true;
        }

        // Le montant peut inclure des frais payes par le client ; il ne peut
        // en aucun cas etre inferieur au montant du.
        return (int) round((float) $payload['amount']) >= (int) $payment->amount;
    }

    private function ensureProviderReady(PaymentGateway $gateway): void
    {
        if (! $this->canOpenPayments($gateway)) {
            throw new PaymentException('Le paiement en ligne n\'est pas encore disponible. Réessayez plus tard.', 503);
        }
    }

    /** En production, un prestataire en mode test n'ouvre aucun paiement. */
    private function canOpenPayments(PaymentGateway $gateway): bool
    {
        if (app()->isProduction() && $this->productionCheck->usesTestMode($gateway)) {
            Log::critical("Paiements bloques : {$gateway->name()} est en mode test en production.");

            return false;
        }

        return $gateway->isConfigured();
    }
}
