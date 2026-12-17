<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook Moneroo (serveur a serveur).
 *
 * En-tete `X-Moneroo-Signature` = HEX(HMAC_SHA256(secret, corps_brut)).
 *
 * Le contenu n'est qu'un signal : le statut et le montant sont relus aupres
 * de Moneroo avant de valider quoi que ce soit. Un meme evenement recu deux
 * fois est donc sans effet.
 */
class MonerooWebhookController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('moneroo.webhook_secret');

        if ($secret === '') {
            Log::error('Moneroo webhook : MONEROO_WEBHOOK_SECRET n\'est pas configure.');

            return response()->json(['message' => 'Webhook not configured.'], 503);
        }

        $expected = hash_hmac('sha256', $request->getContent(), $secret);

        if (! hash_equals($expected, (string) $request->header('X-Moneroo-Signature'))) {
            return response()->json(['message' => 'Invalid signature.'], 403);
        }

        $event = json_decode($request->getContent(), true);

        if (! is_array($event)) {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }

        $name = $event['event'] ?? null;
        $transactionId = data_get($event, 'data.id');

        // Les versements (`payout.*`) et l'ouverture d'un paiement n'apprennent rien.
        if (! is_string($name)
            || ! str_starts_with($name, 'payment.')
            || $name === 'payment.initiated'
            || ! is_string($transactionId)
            || $transactionId === '') {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        try {
            $payment = $this->payments->handleProviderEvent('moneroo', $transactionId);
        } catch (PaymentException $exception) {
            // Moneroo renverra l'evenement.
            Log::warning('Moneroo webhook : verification impossible', [
                'transaction' => $transactionId,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Verification unavailable.'], 503);
        }

        return response()->json(['received' => true, 'ignored' => $payment === null]);
    }
}
