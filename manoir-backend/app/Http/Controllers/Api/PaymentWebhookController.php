<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\PaymentProviders;
use App\Exceptions\NotificationMustBeReadable;
use App\Exceptions\NotificationMustBeSigned;
use App\Http\Controllers\Concerns\ReadsRawHeaders;
use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhooks Moneroo, FedaPay et KkiaPay (serveur a serveur).
 *
 * Le contenu n'est qu'un signal : le statut et le montant sont relus aupres du
 * prestataire avant de valider quoi que ce soit. Un meme evenement recu deux
 * fois est donc sans effet.
 */
class PaymentWebhookController extends Controller
{
    use ReadsRawHeaders;

    public function __construct(
        private readonly PaymentProviders $providers,
        private readonly PaymentService $payments,
    ) {}

    public function __invoke(Request $request, string $provider): JsonResponse
    {
        $paymentProvider = $this->providers->for($provider);
        abort_if($paymentProvider === null, 404);

        try {
            $notification = $paymentProvider->readNotification($request->getContent(), $this->headers($request));
        } catch (NotificationMustBeSigned $refusal) {
            return response()->json(['message' => $refusal->getMessage()], 401);
        } catch (NotificationMustBeReadable $refusal) {
            return response()->json(['message' => $refusal->getMessage()], 400);
        }

        if ($notification === null) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        try {
            $payment = $this->payments->handleProviderEvent(
                $provider,
                $notification['transaction'],
                $notification['payment_references'][0] ?? null,
            );
        } catch (PaymentException $exception) {
            // Le prestataire renverra l'evenement.
            Log::warning('Webhook de paiement : verification impossible', [
                'provider' => $provider,
                'transaction' => $notification['transaction'],
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Verification unavailable.'], 503);
        }

        return response()->json(['received' => true, 'ignored' => $payment === null]);
    }
}
