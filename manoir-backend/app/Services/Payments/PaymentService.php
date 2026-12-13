<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\Reservation;
use App\Models\StayExtension;
use App\Models\StayVoucher;
use App\Models\User;
use App\Services\Auth\SecurityLogger;
use App\Services\GoogleCalendarWriter;
use App\Services\Notifications\RequestMailer;
use App\Services\ReservationNotificationService;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

use function Illuminate\Support\defer;

/**
 * Point UNIQUE de gestion des paiements en ligne (FeexPay).
 *
 * Le client paie dans la fenetre du SDK JavaScript officiel FeexPay,
 * pre-remplie avec les informations de son compte. Le navigateur ne
 * transmet ensuite que la reference de la transaction.
 *
 * - initiate*()            : prepare une tentative (montant, reference unique,
 *                            cle d'idempotence) et la configuration du SDK ;
 * - confirm() / refresh()  : verifient la transaction aupres de FeexPay ;
 * - applyProviderStatus()  : seule methode qui fait passer un paiement a
 *                            l'etat final. Idempotente : un meme statut
 *                            applique deux fois ne produit qu'un seul Bon de
 *                            Sejour. Le webhook FeexPay passe par
 *                            handleProviderNotification(), qui y mene.
 *
 * Le statut n'est JAMAIS deduit du navigateur en LIVE. En SANDBOX, le SDK
 * officiel simule le paiement : son resultat est retenu (test uniquement).
 */
class PaymentService
{
    /** Une tentative non aboutie est reproposee pendant ce delai (meme reference). */
    private const REUSE_PENDING_MINUTES = 60;

    public function __construct(
        private readonly FeexPayClient $feexpay,
        private readonly SecurityLogger $securityLogger,
        private readonly RequestMailer $mailer,
    ) {}

    public function isSandbox(): bool
    {
        return $this->feexpay->isSandbox();
    }

    /**
     * Le paiement en ligne peut etre propose (cles FeexPay renseignees).
     */
    public function isAvailable(): bool
    {
        return $this->feexpay->isConfigured();
    }

    /**
     * @throws PaymentException
     */
    public function initiateForReservation(Reservation $reservation, User $user): Payment
    {
        $this->ensureProviderReady();

        if ($paid = $this->settleStartedAttempts($reservation->payments()->whereNull('stay_extension_id'))) {
            return $paid;
        }

        return DB::transaction(function () use ($reservation) {
            /** @var Reservation $locked */
            $locked = Reservation::whereKey($reservation->id)->lockForUpdate()->firstOrFail();
            $locked->expireIfPaymentDeadlinePassed();

            if ($locked->status !== 'VALIDEE_PAIEMENT_REQUIS') {
                throw new PaymentException(match ($locked->status) {
                    'EN_ATTENTE' => 'Votre demande n\'a pas encore ete validee par l\'administration : le paiement sera ouvert apres validation.',
                    'EXPIREE' => 'Le delai de paiement a expire. Faites une nouvelle demande.',
                    'SEJOUR_PAYE', 'CONFIRMEE' => 'Ce sejour est deja paye.',
                    default => 'Cette reservation ne peut pas etre payee.',
                });
            }

            if ($locked->isExpired()) {
                throw new PaymentException('Le delai de paiement a expire. Faites une nouvelle demande.');
            }

            $amount = $locked->amountDue();

            if ($amount <= 0) {
                throw new PaymentException('Ce sejour est deja integralement regle.');
            }

            $locked->loadMissing('room');
            if ($locked->room && ! $locked->room->isAvailableForDates(
                $locked->check_in->toDateString(),
                $locked->check_out->toDateString(),
                $locked->id
            )) {
                throw new PaymentException('Cet appartement n\'est plus disponible sur ces dates. Aucun paiement n\'a ete engage.');
            }

            return $this->reusablePendingAttempt($locked->payments()->whereNull('stay_extension_id'), $amount)
                ?? $this->createAttempt($locked, null, Payment::TYPE_STAY, $amount);
        });
    }

    /**
     * @throws PaymentException
     */
    public function initiateForExtension(StayExtension $extension, User $user): Payment
    {
        $this->ensureProviderReady();

        if ($paid = $this->settleStartedAttempts($extension->payments())) {
            return $paid;
        }

        return DB::transaction(function () use ($extension) {
            /** @var StayExtension $locked */
            $locked = StayExtension::whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === StayExtension::STATUS_AWAITING_PAYMENT && ! $locked->isPayable()) {
                $locked->update(['status' => StayExtension::STATUS_EXPIRED, 'processed_at' => now()]);
            }

            if ($locked->status !== StayExtension::STATUS_AWAITING_PAYMENT) {
                throw new PaymentException(match ($locked->status) {
                    StayExtension::STATUS_PENDING => 'Votre demande de prolongation doit d\'abord etre validee par l\'administration.',
                    StayExtension::STATUS_PAID => 'Cette prolongation est deja payee.',
                    StayExtension::STATUS_EXPIRED => 'Le delai de paiement de cette prolongation a expire.',
                    default => 'Cette prolongation ne peut pas etre payee.',
                });
            }

            return $this->reusablePendingAttempt($locked->payments(), (int) $locked->amount)
                ?? $this->createAttempt($locked->reservation, $locked, Payment::TYPE_EXTENSION, (int) $locked->amount);
        });
    }

    /**
     * Configuration du SDK FeexPay et informations du compte du client.
     *
     * @return array<string, mixed>
     */
    public function checkoutConfig(Payment $payment): array
    {
        return $this->feexpay->checkoutConfig($payment);
    }

    /**
     * Le SDK annonce une transaction : le serveur la verifie aupres de
     * FeexPay avant toute chose (statut, montant, reference du paiement).
     *
     * `$widgetOutcome` (success / failed) n'est utilise qu'en SANDBOX, ou le
     * SDK officiel simule le paiement sans appeler FeexPay.
     *
     * @throws PaymentException
     */
    public function confirm(Payment $payment, string $transactionId, ?string $widgetOutcome = null): Payment
    {
        if ($payment->isFinal()) {
            return $payment;
        }

        if ($payment->provider !== $this->feexpay->name()) {
            throw new PaymentException('Ce paiement ne peut pas etre confirme.');
        }

        $this->ensureProviderReady();

        if ($this->feexpay->trustsWidgetResult()) {
            return $this->confirmFromWidget($payment, $transactionId, $widgetOutcome);
        }

        $transaction = $this->feexpay->verifyTransaction($transactionId);

        if (! $transaction->found()) {
            // Transaction inconnue de FeexPay (ou FeexPay injoignable) : le
            // paiement reste en attente, rien n'est valide.
            if ($transaction->reachedProvider()) {
                $this->securityLogger->warning('payment.unknown_transaction', ['payment_id' => $payment->id]);
            }
            $payment->forceFill(['last_checked_at' => now()])->save();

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

            throw new PaymentException('Cette transaction a deja ete utilisee.', 409);
        }

        return $this->applyTransaction($payment->fresh(), $transaction);
    }

    /**
     * Nouvelle verification d'un paiement dont la transaction est connue.
     */
    public function refresh(Payment $payment): Payment
    {
        // Paiements finalises, anciens prestataires, ou transaction pas encore annoncee.
        if ($payment->isFinal() || $payment->provider !== $this->feexpay->name() || ! $payment->provider_reference) {
            return $payment;
        }

        $this->ensureProviderReady();

        if ($this->feexpay->trustsWidgetResult()) {
            // SANDBOX : FeexPay ne connait pas les transactions simulees par le SDK.
            return $payment;
        }

        $transaction = $this->feexpay->verifyTransaction($payment->provider_reference);
        $payment->forceFill(array_filter([
            'last_checked_at' => now(),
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

        return $this->applyTransaction($payment->fresh(), $transaction);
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

        if ($payment->isFinal()) {
            return $payment;
        }

        if ($payment->provider_reference !== null && $payment->provider_reference !== $reference) {
            $this->securityLogger->warning('payment.foreign_transaction_rejected', [
                'payment_id' => $payment->id,
                'expected' => $payment->provider_reference,
                'received' => $reference,
            ]);

            return null;
        }

        if ($payment->provider_reference === null) {
            try {
                $payment->forceFill([
                    'provider_reference' => $reference,
                    'channel' => $this->channelFromNotification($payload) ?? $payment->channel,
                    'last_checked_at' => now(),
                ])->save();
            } catch (UniqueConstraintViolationException) {
                // Une meme transaction ne peut regler qu'un seul paiement.
                $this->securityLogger->warning('payment.reference_already_used', ['payment_id' => $payment->id]);

                return null;
            }
        }

        $status = $this->normalizeProviderStatus($status);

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
     * 1. par la reference FeexPay (paiement deja annonce par le navigateur) ;
     * 2. par `callback_info` / `custom_id` (notre `transaction_id`), car le
     *    webhook peut preceder le retour du client.
     *
     * @param  array<string, mixed>  $payload
     */
    private function findPaymentForNotification(string $reference, array $payload): ?Payment
    {
        $payment = Payment::where('provider_reference', $reference)->first();

        if ($payment) {
            return $payment;
        }

        $candidates = $this->paymentReferenceCandidates($payload);

        return $candidates === []
            ? null
            : Payment::whereIn('transaction_id', $candidates)->first();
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
     * Applique un statut FeexPay (normalise : SUCCESSFUL, FAILED, PENDING).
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
            $payment->forceFill(['provider_status' => 'PENDING'])->save();

            return $payment->fresh();
        }

        $justConfirmed = false;

        try {
            $justConfirmed = DB::transaction(function () use ($payment, $providerStatus, $reason, $providerPayload) {
                /** @var Payment $locked */
                $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

                if ($locked->isFinal()) {
                    return false;
                }

                if ($providerStatus !== 'SUCCESSFUL') {
                    $locked->forceFill([
                        'status' => Payment::STATUS_FAILED,
                        'provider_status' => $providerStatus,
                        'failure_reason' => $reason ?: 'Paiement refuse ou annule.',
                    ])->save();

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

                $this->finalizeSuccess($locked);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            // Deux confirmations simultanees : l'autre a deja emis le bon.
            return $payment->fresh();
        }

        $payment = $payment->fresh(['reservation.user', 'reservation.room', 'stayExtension', 'voucher']);

        if ($justConfirmed) {
            if ($deferSideEffects) {
                defer(fn () => $this->afterSuccess($payment));
            } else {
                $this->afterSuccess($payment);
            }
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
            throw new PaymentException('Cette transaction a deja ete utilisee.', 409);
        }

        Log::warning('FeexPay SANDBOX : resultat du SDK retenu sans verification serveur', [
            'payment_id' => $payment->id,
            'outcome' => $widgetOutcome,
        ]);

        return match ($widgetOutcome) {
            'success' => $this->applyProviderStatus($payment->fresh(), 'SUCCESSFUL', null, ['amount' => $payment->amount]),
            'failed' => $this->applyProviderStatus($payment->fresh(), 'FAILED', 'Paiement refuse (SDK FeexPay, sandbox).'),
            default => $payment->fresh(),
        };
    }

    /**
     * Applique le resultat d'une verification FeexPay. Un succes exige un
     * montant connu et au moins egal au montant du.
     */
    private function applyTransaction(Payment $payment, FeexPayTransaction $transaction): Payment
    {
        $status = $transaction->status();

        if ($status === 'SUCCESSFUL' && $transaction->amount() === null) {
            $this->securityLogger->warning('payment.amount_missing', ['payment_id' => $payment->id]);

            return $payment;
        }

        return match ($status) {
            'SUCCESSFUL' => $this->applyProviderStatus($payment, 'SUCCESSFUL', null, ['amount' => $transaction->amount()]),
            'FAILED' => $this->applyProviderStatus($payment, 'FAILED', $transaction->failureMessage()),
            default => $this->applyProviderStatus($payment, 'PENDING'),
        };
    }

    /**
     * Tentative encore vierge pour le meme montant : on la repropose plutot
     * que d'en creer une nouvelle (un double clic ou un rechargement ne doit
     * jamais produire deux paiements). Une tentative deja lancee chez FeexPay
     * (reference connue) n'est jamais reproposee.
     *
     * @param  HasMany<Payment, *>  $payments
     */
    private function reusablePendingAttempt(HasMany $payments, int $amount): ?Payment
    {
        return (clone $payments)
            ->where('status', Payment::STATUS_PENDING)
            ->where('payment_method', 'widget')
            ->where('provider', $this->feexpay->name())
            ->whereNull('provider_reference')
            ->where('amount', $amount)
            ->where('created_at', '>', now()->subMinutes(self::REUSE_PENDING_MINUTES))
            ->latest()
            ->first();
    }

    /**
     * Tentatives deja annoncees par le SDK mais encore en attente (validation
     * sur le telephone du client) : leur statut est verifie avant d'en ouvrir
     * une autre. Renvoie le paiement s'il a abouti entre-temps.
     *
     * @param  HasMany<Payment, *>  $payments
     */
    private function settleStartedAttempts(HasMany $payments): ?Payment
    {
        $started = (clone $payments)
            ->where('status', Payment::STATUS_PENDING)
            ->where('provider', $this->feexpay->name())
            ->whereNotNull('provider_reference')
            ->where('created_at', '>', now()->subMinutes(self::REUSE_PENDING_MINUTES))
            ->get();

        foreach ($started as $attempt) {
            $refreshed = $this->refresh($attempt);

            if ($refreshed->status === Payment::STATUS_SUCCESS) {
                return $refreshed;
            }
        }

        return null;
    }

    private function createAttempt(Reservation $reservation, ?StayExtension $extension, string $type, int $amount): Payment
    {
        return Payment::create([
            'reservation_id' => $reservation->id,
            'stay_extension_id' => $extension?->id,
            'payment_method' => 'widget',
            'provider' => $this->feexpay->name(),
            // Reference lisible, unique et sans espace, transmise a FeexPay
            // (`callback_info`) : elle relie la transaction a ce paiement.
            'transaction_id' => 'MANOIR'.$reservation->id.strtoupper(Str::random(10)),
            // Une cle = une tentative de paiement, conservee jusqu'a l'etat final.
            'idempotency_key' => (string) Str::uuid(),
            'payment_type' => $type,
            'status' => Payment::STATUS_PENDING,
            'amount' => $amount,
            'metadata' => ['initiated_at' => now()->toIso8601String()],
        ]);
    }

    private function finalizeSuccess(Payment $payment): void
    {
        $now = now();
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

        /** @var Reservation $reservation */
        $reservation = Reservation::whereKey($payment->reservation_id)->lockForUpdate()->firstOrFail();

        if ($payment->stay_extension_id) {
            /** @var StayExtension $extension */
            $extension = StayExtension::whereKey($payment->stay_extension_id)->lockForUpdate()->firstOrFail();

            $extension->update([
                'status' => StayExtension::STATUS_PAID,
                'paid_at' => $now,
                'processed_at' => $now,
            ]);

            // Les nuits payees rejoignent le sejour.
            $reservation->update([
                'check_out' => $extension->requested_check_out,
                'stay_amount' => (int) $reservation->stay_amount + (int) $extension->amount,
                'total_price' => (int) $reservation->total_price + (int) $extension->amount,
            ]);

            return;
        }

        if (! in_array($reservation->status, ['VALIDEE_PAIEMENT_REQUIS', 'CONFIRMEE'], true)) {
            // Paiement arrive apres expiration ou annulation : l'argent est
            // encaisse, l'administration doit trancher (sejour ou remboursement).
            $this->securityLogger->warning('payment.received_for_inactive_reservation', [
                'payment_id' => $payment->id,
                'reservation_id' => $reservation->id,
                'reservation_status' => $reservation->status,
            ]);
        }

        $reservation->update([
            'status' => 'SEJOUR_PAYE',
            'paid_at' => $reservation->paid_at ?? $now,
            'stay_paid_at' => $now,
            'stay_invoice_number' => $voucherNumber,
        ]);
    }

    private function afterSuccess(Payment $payment): void
    {
        $reservation = $payment->reservation;
        $amount = number_format((int) $payment->amount, 0, ',', ' ');
        $isExtension = $payment->stay_extension_id !== null;

        // Le sejour paye (ou prolonge) doit apparaitre dans l'agenda de
        // l'appartement. Une panne de Google n'annule pas le paiement.
        try {
            app(GoogleCalendarWriter::class)->publier($reservation->loadMissing(['room', 'user']));
        } catch (\Throwable $exception) {
            Log::warning('Agenda Google non mis a jour apres paiement : '.$exception->getMessage());
        }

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
     * Le montant renvoye par FeexPay, s'il est fourni, doit etre celui du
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

    private function ensureProviderReady(): void
    {
        if (! $this->feexpay->isConfigured()) {
            throw new PaymentException('Le paiement en ligne n\'est pas encore disponible. Reessayez plus tard.', 503);
        }
    }
}
