<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Payments\PaymentException;
use App\Services\Payments\PaymentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Webhook FedaPay (serveur a serveur).
 *
 * En-tete `X-FEDAPAY-SIGNATURE` : « t=<horodatage>,s=<signature> », ou
 *
 *   signature = HEX(HMAC_SHA256(secret, horodatage + "." + corps_brut))
 *
 * Le contenu n'est qu'un signal : le statut et le montant sont relus aupres
 * de FedaPay avant de valider quoi que ce soit. Un meme evenement recu deux
 * fois est donc sans effet.
 */
class FedaPayWebhookController extends Controller
{
    public function __construct(private readonly PaymentService $payments) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('fedapay.webhook_secret');

        if ($secret === '') {
            Log::error('FedaPay webhook : FEDAPAY_WEBHOOK_SECRET n\'est pas configure.');

            return response()->json(['message' => 'Webhook not configured.'], 503);
        }

        if (! $this->signatureIsValid($secret, $request->getContent(), (string) $request->header('X-FEDAPAY-SIGNATURE'))) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        $event = json_decode($request->getContent(), true);

        if (! is_array($event)) {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }

        $name = $event['name'] ?? $event['type'] ?? null;
        $transactionId = $this->transactionId($event);

        // Clients, versements... ne concernent pas les paiements des sejours.
        if (! is_string($name) || ! str_starts_with($name, 'transaction.') || $transactionId === null) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        try {
            $payment = $this->payments->handleProviderEvent('fedapay', $transactionId);
        } catch (PaymentException $exception) {
            // FedaPay renverra l'evenement.
            Log::warning('FedaPay webhook : verification impossible', [
                'transaction' => $transactionId,
                'error' => $exception->getMessage(),
            ]);

            return response()->json(['message' => 'Verification unavailable.'], 503);
        }

        return response()->json(['received' => true, 'ignored' => $payment === null]);
    }

    /**
     * @param  array<string, mixed>  $event
     */
    private function transactionId(array $event): ?string
    {
        $entity = $event['entity'] ?? null;

        if (is_string($entity)) {
            $entity = json_decode($entity, true);
        }

        $id = (is_array($entity) ? ($entity['id'] ?? null) : null) ?? $event['object_id'] ?? null;

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (string) $id : null;
    }

    private function signatureIsValid(string $secret, string $rawBody, string $header): bool
    {
        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $item) {
            [$key, $value] = array_pad(explode('=', trim($item), 2), 2, '');

            if ($key === 't' && ctype_digit($value)) {
                $timestamp = $value;
            } elseif ($key === 's' && $value !== '') {
                $signatures[] = $value;
            }
        }

        // Un envoi trop ancien peut etre un message intercepte puis rejoue.
        if ($timestamp === null || abs(time() - (int) $timestamp) > max(1, (int) config('fedapay.webhook_tolerance', 300))) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }
}
