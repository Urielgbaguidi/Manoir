<?php

namespace App\Http\Controllers\Api;

use App\Contracts\Services\PaymentProviders;
use App\Exceptions\NotificationMustBeReadable;
use App\Exceptions\NotificationMustBeSigned;
use App\Http\Controllers\Concerns\ReadsRawHeaders;
use App\Http\Controllers\Controller;
use App\Models\FeexPayWebhookDelivery;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Webhook FeexPay (serveur a serveur).
 *
 * Un `delivery_id` deja traite renvoie 200 sans retraitement. Une erreur
 * inattendue renvoie 500 pour que FeexPay reessaie.
 */
class FeexPayWebhookController extends Controller
{
    use ReadsRawHeaders;

    public function __construct(
        private readonly PaymentProviders $providers,
        private readonly PaymentService $payments,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $provider = $this->providers->for('feexpay');
        abort_if($provider === null, 404);

        $headers = $this->headers($request);

        try {
            $notification = $provider->readNotification($request->getContent(), $headers);
        } catch (NotificationMustBeSigned $refusal) {
            return response()->json(['message' => $refusal->getMessage()], 401);
        } catch (NotificationMustBeReadable $refusal) {
            return response()->json(['message' => $refusal->getMessage()], 400);
        }

        if ($notification === null) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        $delivery = FeexPayWebhookDelivery::createOrFirst(
            ['delivery_id' => $notification['delivery_id']],
            [
                'event' => ($headers['x-feexpay-event'] ?? '') ?: null,
                'reference' => mb_substr($notification['transaction'], 0, 100),
                'status' => $notification['status'],
                // Corps brut : Laravel remplace les textes vides par null.
                'payload' => json_decode($request->getContent(), true),
                'received_at' => now(),
            ]
        );

        // Un envoi dont le traitement a ete interrompu est repris : appliquer deux
        // fois le meme statut est sans effet.
        if (! $delivery->wasRecentlyCreated && $delivery->processed_at !== null) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        try {
            $payment = $this->payments->handleProviderNotification('feexpay', $notification);
        } catch (Throwable $exception) {
            Log::error('FeexPay webhook : echec du traitement.', [
                'delivery_id' => $notification['delivery_id'],
                'reference' => $notification['transaction'],
                'status' => $notification['status'],
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Webhook processing failed.'], 500);
        }

        $delivery->forceFill(['processed_at' => now()])->save();

        return response()->json([
            'received' => true,
            'payment_id' => $payment?->id,
        ]);
    }
}
