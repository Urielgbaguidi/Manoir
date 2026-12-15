<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payments\KkiapayClient;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook KkiaPay (serveur a serveur).
 *
 * KkiaPay renvoie tel quel, dans `x-kkiapay-secret`, le secret choisi en creant
 * le webhook : le corps n'est donc pas signe. Il ne sert que de signal : le
 * statut, le montant et la reference sont relus aupres de KkiaPay avant de
 * valider quoi que ce soit.
 */
class KkiapayWebhookController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('kkiapay.webhook_secret');

        if ($secret === '') {
            Log::error('KkiaPay webhook : KKIAPAY_WEBHOOK_SECRET n\'est pas configure.');

            return response()->json(['message' => 'Webhook not configured.'], 503);
        }

        if (! hash_equals($secret, (string) $request->header('x-kkiapay-secret'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $transactionId = $request->json('transactionId');
        $reference = $request->json('partnerId');

        // Meme format que la reference annoncee par le navigateur.
        if (! is_string($transactionId) || preg_match('/^[A-Za-z0-9_\-]{1,100}$/', $transactionId) !== 1) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        try {
            $payment = $this->payments->handleProviderEvent(
                'kkiapay',
                $transactionId,
                is_string($reference) ? KkiapayClient::paymentReference($reference) : null,
            );
        } catch (PaymentException $exception) {
            // KkiaPay renverra l'evenement.
            Log::warning('KkiaPay webhook : verification impossible', [
                'transaction' => $transactionId,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Verification unavailable.'], 503);
        }

        return response()->json(['received' => true, 'ignored' => $payment === null]);
    }
}
