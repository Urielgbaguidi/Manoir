<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\PaymentRelay;
use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Services\Payments\PaymentException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Appels de la fenetre FeexPay, transmis a FeexPay par le serveur pour que la
 * cle API n'arrive jamais dans le navigateur (voir PaymentRelay).
 *
 * @phpstan-import-type RelayAnswer from PaymentRelay
 */
class FeexPayRelayController extends Controller
{
    public function __construct(private readonly PaymentRelay $relay) {}

    public function send(Request $request, string $paymentId, string $operation): JsonResponse
    {
        $payment = $this->ownedPayment($request, $paymentId);
        // Corps brut : Laravel remplace les textes vides par null, que FeexPay
        // n'attend pas.
        $body = json_decode($request->getContent(), true);

        return $this->respond(fn () => $this->relay->send($payment, $operation, is_array($body) ? $body : []));
    }

    public function status(Request $request, string $paymentId, string $reference): JsonResponse
    {
        $payment = $this->ownedPayment($request, $paymentId);

        return $this->respond(fn () => $this->relay->status($payment, $reference));
    }

    private function ownedPayment(Request $request, string $paymentId): Payment
    {
        return Payment::query()
            ->whereHas('reservation', fn ($query) => $query->where('user_id', $request->user()->id))
            ->findOrFail($paymentId);
    }

    /**
     * @param  callable(): RelayAnswer  $action
     */
    private function respond(callable $action): JsonResponse
    {
        try {
            $answer = $action();
        } catch (PaymentException $exception) {
            return response()->json(['message' => $exception->getMessage()], $exception->status);
        }

        // Un refus de NOTRE cle n'est pas une session expiree : le site
        // renouvellerait la session et renverrait le paiement. 422 : rien n'a ete
        // cree, les dates se liberent.
        $status = in_array($answer['status'], [401, 403, 419], true) ? 422 : $answer['status'];

        return response()->json($answer['body'] ?: (object) [], $status);
    }
}
