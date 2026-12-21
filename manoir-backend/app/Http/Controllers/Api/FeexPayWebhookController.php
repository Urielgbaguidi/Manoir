<?php

namespace App\Http\Controllers\Api;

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
 * FeexPay signe chaque envoi avec un secret propre a l'URL :
 *
 *   signature = HEX(HMAC_SHA256(secret, timestamp + "." + delivery_id + "." + corps_brut))
 *
 * L'en-tete `x-feexpay-signature` peut contenir plusieurs signatures
 * (`v1=...,v1=...`) pendant le renouvellement du secret. Le corps brut doit
 * etre lu avant tout parsing JSON, sinon la signature ne correspond plus.
 *
 * Un `delivery_id` deja traite renvoie 200 sans retraitement. Une erreur
 * inattendue renvoie 500 pour que FeexPay reessaie.
 */
class FeexPayWebhookController extends Controller
{
    /** Tolerance entre l'horodatage FeexPay et l'heure du serveur (secondes). */
    private const DEFAULT_TOLERANCE_SECONDS = 300;

    public function __construct(private readonly PaymentService $payments) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = (string) config('feexpay.webhook_secret');

        if ($secret === '') {
            Log::error('FeexPay webhook : FEEXPAY_WEBHOOK_SECRET n\'est pas configure.');

            return response()->json(['message' => 'Webhook not configured.'], 503);
        }

        $rawBody = $request->getContent();
        $timestamp = $this->header($request, 'x-feexpay-timestamp');
        $deliveryId = $this->header($request, 'x-feexpay-delivery-id');
        $event = $this->header($request, 'x-feexpay-event');
        $signature = $this->header($request, 'x-feexpay-signature');

        if ($timestamp === '' || $deliveryId === '' || $signature === '') {
            return response()->json(['message' => 'Missing signature headers.'], 401);
        }

        if (! ctype_digit($timestamp) || ! $this->timestampIsFresh($timestamp)) {
            return response()->json(['message' => 'Stale webhook.'], 401);
        }

        if (! $this->signatureIsValid($secret, $timestamp, $deliveryId, $rawBody, $signature)) {
            return response()->json(['message' => 'Invalid signature.'], 401);
        }

        // Les evenements de payout ne concernent pas les paiements clients.
        if ($event !== '' && ! str_starts_with($event, 'transaction.')) {
            return response()->json(['received' => true, 'ignored' => true]);
        }

        $payload = json_decode($rawBody, true);

        if (! is_array($payload)) {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }

        // Un evenement sandbox (`env` = "sandbox") n'est jamais un paiement
        // reel : ignore en LIVE, comme le recommande FeexPay.
        if ($this->isSandboxEventInLive($payload)) {
            Log::warning('FeexPay webhook : evenement sandbox ignore en LIVE.', ['delivery_id' => $deliveryId]);

            return response()->json(['received' => true, 'ignored' => true]);
        }

        $reference = $payload['reference'] ?? null;
        $status = $payload['status'] ?? null;

        if (! is_string($reference) || trim($reference) === '' || ! is_string($status) || trim($status) === '') {
            return response()->json(['message' => 'Invalid payload.'], 400);
        }

        $reference = trim($reference);
        $status = strtoupper(trim($status));

        $delivery = FeexPayWebhookDelivery::createOrFirst(
            ['delivery_id' => $deliveryId],
            [
                'event' => $event !== '' ? $event : null,
                'reference' => mb_substr($reference, 0, 100),
                'status' => mb_substr($status, 0, 30),
                'payload' => $payload,
                'received_at' => now(),
            ]
        );

        // Un envoi dont le traitement a ete interrompu est repris : appliquer deux
        // fois le meme statut est sans effet.
        if (! $delivery->wasRecentlyCreated && $delivery->processed_at !== null) {
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        try {
            $payment = $this->payments->handleProviderNotification($reference, $status, $payload);
        } catch (Throwable $exception) {
            Log::error('FeexPay webhook : echec du traitement.', [
                'delivery_id' => $deliveryId,
                'reference' => $reference,
                'status' => $status,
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

    private function header(Request $request, string $name): string
    {
        $value = $request->header($name);

        return is_array($value) ? (string) reset($value) : (string) $value;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function isSandboxEventInLive(array $payload): bool
    {
        $environment = $payload['env'] ?? null;

        return config('feexpay.mode') === 'LIVE'
            && is_string($environment)
            && strtolower(trim($environment)) === 'sandbox';
    }

    private function timestampIsFresh(string $timestamp): bool
    {
        $tolerance = max(1, (int) config('feexpay.webhook_tolerance', self::DEFAULT_TOLERANCE_SECONDS));

        return abs(time() - (int) $timestamp) <= $tolerance;
    }

    private function signatureIsValid(
        string $secret,
        string $timestamp,
        string $deliveryId,
        string $rawBody,
        string $signatureHeader,
    ): bool {
        $expected = hash_hmac('sha256', $timestamp.'.'.$deliveryId.'.'.$rawBody, $secret);

        foreach (explode(',', $signatureHeader) as $candidate) {
            [$version, $value] = array_pad(explode('=', trim($candidate), 2), 2, '');

            if ($version === 'v1' && $value !== '' && hash_equals($expected, $value)) {
                return true;
            }
        }

        return false;
    }
}
