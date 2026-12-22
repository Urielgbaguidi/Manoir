<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reservations\VerifyPaymentRequest;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\StayExtension;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Paiements en ligne cote client (Moneroo, FedaPay, KkiaPay ou FeexPay,
 * selon PAYMENT_PROVIDER).
 *
 * 1. `initiate*` prepare la tentative et renvoie de quoi ouvrir la fenetre du
 *    prestataire, sous la cle qui porte son nom ;
 * 2. le client paie dans cette fenetre ;
 * 3. `verify` interroge le prestataire : seule source fiable du statut.
 * Les webhooks mettent aussi le statut a jour cote serveur, notamment si le
 * client ne revient pas sur le site.
 */
class PaymentController extends Controller
{
    /** Message d'echec montre au client, sans detail technique du prestataire. */
    private const PUBLIC_FAILURE_MESSAGE = 'Le paiement n\'a pas abouti. Aucun montant n\'a été validé : vous pouvez réessayer.';

    public function __construct(private readonly PaymentService $payments) {}

    /**
     * Disponibilite du paiement en ligne (cles du prestataire renseignees ou non).
     */
    public function channels(): JsonResponse
    {
        return response()->json([
            'provider' => $this->payments->providerName(),
            'mode' => $this->payments->isSandbox() ? 'SANDBOX' : 'LIVE',
            'available' => $this->payments->isAvailable(),
            'channels' => [],
        ]);
    }

    /**
     * Prepare (ou repropose) la tentative et renvoie les informations de la
     * fenetre de paiement.
     */
    public function initiateForReservation(Request $request, string $id): JsonResponse
    {
        $reservation = Reservation::where('user_id', $request->user()->id)->findOrFail($id);

        return $this->respond(fn () => $this->payments->initiateForReservation($reservation, $request->user()), 201, true);
    }

    public function initiateForExtension(Request $request, string $id): JsonResponse
    {
        $extension = StayExtension::where('user_id', $request->user()->id)->with('reservation')->findOrFail($id);

        return $this->respond(fn () => $this->payments->initiateForExtension($extension, $request->user()), 201, true);
    }

    /**
     * Verification aupres du prestataire. `transaction_id` (KkiaPay et
     * FeexPay) est la reference annoncee par la fenetre : elle n'est retenue que
     * si le prestataire la confirme (sauf sandbox FeexPay). Sans reference, la transaction deja connue
     * est reverifiee (toujours le cas avec Moneroo et FedaPay) ; `outcome` = `failed`
     * signale alors que le client a annule ou quitte le paiement.
     */
    public function verify(VerifyPaymentRequest $request, string $paymentId): JsonResponse
    {
        $payment = $this->ownedPayment($request, fn ($query) => $query->whereKey($paymentId));
        $transactionId = $request->validated('transaction_id');

        return $this->respond(
            fn () => $transactionId
                ? $this->payments->confirm($payment, $transactionId, $request->validated('outcome'), $request->validated('network'))
                : $this->payments->verifyReturn($payment, $request->validated('outcome') === 'failed'),
            200
        );
    }

    /**
     * Le client envoie son paiement : appele par le site juste AVANT que la
     * demande parte chez le prestataire. La reservation passe « paiement en
     * cours » et garde ses dates ; refuse si l'heure limite est passee.
     */
    public function submit(Request $request, string $paymentId): JsonResponse
    {
        $payment = $this->ownedPayment($request, fn ($query) => $query->whereKey($paymentId));

        return $this->respond(fn () => $this->payments->markSubmitted($payment), 200);
    }

    /** Le prestataire n'a pas cree de transaction (numero invalide, reseau indisponible). */
    public function cancelSubmission(Request $request, string $paymentId): JsonResponse
    {
        $payment = $this->ownedPayment($request, fn ($query) => $query->whereKey($paymentId));

        return $this->respond(fn () => $this->payments->cancelSubmission($payment), 200);
    }

    public function status(Request $request, string $paymentId): JsonResponse
    {
        $payment = $this->ownedPayment($request, fn ($query) => $query->whereKey($paymentId));

        return response()->json($this->present($payment));
    }

    /**
     * @param  callable(Builder<Payment>): mixed  $constraint
     */
    private function ownedPayment(Request $request, callable $constraint): Payment
    {
        $query = Payment::query()->whereHas('reservation', fn ($q) => $q->where('user_id', $request->user()->id));
        $constraint($query);

        return $query->firstOrFail();
    }

    /**
     * @param  callable(): Payment  $action
     */
    private function respond(callable $action, int $successStatus = 201, bool $withCheckout = false): JsonResponse
    {
        try {
            return response()->json($this->present($action(), $withCheckout), $successStatus);
        } catch (PaymentException $exception) {
            return $this->failure($exception);
        }
    }

    /**
     * Meme forme que les reponses normales : le paiement concerne, s'il est
     * connu, est directement dans `payment`.
     */
    private function failure(PaymentException $exception): JsonResponse
    {
        $body = $exception->payment ? $this->present($exception->payment) : [];
        $body['message'] = $exception->getMessage();

        return response()->json($body, $exception->status);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Payment $payment, bool $withCheckout = false): array
    {
        $payment->loadMissing(['reservation', 'stayExtension', 'voucher']);
        $voucher = $payment->invoiceVoucher();

        $message = match ($payment->status) {
            Payment::STATUS_SUCCESS => 'Paiement confirmé. Votre Bon de Séjour est disponible.',
            Payment::STATUS_TO_REFUND => 'Votre paiement est arrivé alors que '.$payment->refundReason().'. Il ne confirme pas votre séjour : l\'équipe du Manoir vous contactera pour le remboursement.',
            Payment::STATUS_FAILED => self::PUBLIC_FAILURE_MESSAGE,
            default => 'Finalisez le paiement dans la fenetre de paiement.',
        };

        // De quoi ouvrir la fenetre du prestataire, remis uniquement a la
        // preparation d'un paiement encore ouvert (y compris apres un refus).
        $checkout = $withCheckout && ! $payment->isFinal()
            ? $this->payments->checkoutConfig($payment)
            : null;

        return [
            'moneroo' => $payment->provider === 'moneroo' ? $checkout : null,
            'fedapay' => $payment->provider === 'fedapay' ? $checkout : null,
            'kkiapay' => $payment->provider === 'kkiapay' ? $checkout : null,
            'feexpay' => $payment->provider === 'feexpay' ? $checkout : null,
            'message' => $message,
            'payment' => [
                'id' => $payment->id,
                'reservation_id' => $payment->reservation_id,
                'stay_extension_id' => $payment->stay_extension_id,
                'status' => $payment->status,
                'provider' => $payment->provider,
                'provider_status' => $payment->provider_status,
                'payment_method' => $payment->payment_method,
                'channel' => $payment->channel,
                'method' => $payment->method,
                'payment_type' => $payment->payment_type,
                'amount' => $payment->amount,
                'reference' => $payment->provider_reference,
                // Le motif technique du prestataire reste interne (journal, administration).
                'failure_reason' => $payment->status === Payment::STATUS_FAILED ? self::PUBLIC_FAILURE_MESSAGE : null,
                'paid_at' => $payment->paid_at?->toIso8601String(),
            ],
            'reservation_status' => $payment->reservation?->status,
            'extension_status' => $payment->stayExtension?->status,
            'voucher' => $voucher ? [
                'id' => $voucher->id,
                'number' => $voucher->number,
            ] : null,
        ];
    }
}
