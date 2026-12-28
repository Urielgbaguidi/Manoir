<?php

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * FeexPay (API v2) avec la fenetre du SDK JavaScript officiel.
 *
 * - Navigateur : SDK JavaScript officiel (`FeexPayButton`). La cle API reste
 *   sur le serveur (FEEXPAY_API_KEY) : le SDK recoit un jeton factice et ses
 *   appels passent par FeexPayRelay. L'API fournit aussi les informations du
 *   compte (nom, prenom, e-mail, telephone) qui pre-remplissent la fenetre.
 * - Serveur (LIVE) : chaque paiement annonce par le SDK est verifie
 *   GET {base}/api/transactions/public/single/status/{reference}.
 * - SANDBOX : le SDK officiel simule le paiement sans appeler FeexPay ; le
 *   resultat qu'il annonce est alors retenu (mode de test uniquement).
 */
class FeexPayClient implements PaymentGateway
{
    /** Cle de `callback_info` qui porte la reference de notre paiement. */
    public const PAYMENT_REFERENCE_KEY = 'manoir_payment';

    /**
     * Jetons factices remis au SDK, sans aucun droit chez FeexPay. Le SDK exige
     * seulement qu'un jeton LIVE commence par « fp_ », et l'inverse en SANDBOX.
     */
    public const PLACEHOLDER_TOKEN_LIVE = 'fp_relais_manoir';

    public const PLACEHOLDER_TOKEN_SANDBOX = 'relais_manoir';

    public function name(): string
    {
        return 'feexpay';
    }

    public function isConfigured(): bool
    {
        return filled(config('feexpay.api_key')) && filled(config('feexpay.shop_id'));
    }

    public function isSandbox(): bool
    {
        return config('feexpay.mode') !== 'LIVE';
    }

    /**
     * En SANDBOX, le SDK officiel simule le Mobile Money (reference factice,
     * inconnue de FeexPay) : son resultat est alors retenu. Jamais en LIVE.
     */
    public function trustsWidgetResult(): bool
    {
        return $this->isSandbox();
    }

    /** Le SDK FeexPay cree lui-meme la transaction, dans le navigateur. */
    public function opensTransactionServerSide(): bool
    {
        return false;
    }

    public function attemptLifetimeMinutes(): int
    {
        return 60;
    }

    public function openTransaction(Payment $payment): ?string
    {
        return null;
    }

    /**
     * Options de `FeexPayButton.init()` et informations du compte qui
     * pre-remplissent la fenetre FeexPay.
     *
     * `custom_id` et `callback_info` portent la reference de CE paiement :
     * FeexPay renvoie `callback_info` a la verification, ce qui relie la
     * transaction au paiement.
     *
     * @return array<string, mixed>
     */
    public function checkoutConfig(Payment $payment): array
    {
        $payment->loadMissing('reservation.user');
        $user = $payment->reservation->user;
        [$firstName, $lastName] = $this->splitName($user);

        return [
            'sdk_url' => (string) config('feexpay.sdk_url'),
            'token' => $this->isSandbox() ? self::PLACEHOLDER_TOKEN_SANDBOX : self::PLACEHOLDER_TOKEN_LIVE,
            'shop_id' => (string) config('feexpay.shop_id'),
            'mode' => $this->isSandbox() ? 'SANDBOX' : 'LIVE',
            'amount' => (int) $payment->amount,
            'currency' => (string) config('feexpay.currency', 'XOF'),
            'custom_id' => (string) $payment->transaction_id,
            // 40 caracteres maximum, sans caractere special (exigence FeexPay).
            'description' => mb_substr('Le Manoir '.$payment->transaction_id, 0, 40),
            'callback_info' => [self::PAYMENT_REFERENCE_KEY => (string) $payment->transaction_id],
            // Compte du client (base de donnees) : pre-remplit la fenetre.
            'customer' => [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => (string) ($user?->email ?? ''),
                'phone' => (string) (self::nationalNumber((string) ($user?->phone ?? '')) ?? ''),
            ],
        ];
    }

    public function verifyTransaction(string $reference): FeexPayTransaction
    {
        if (! $this->isConfigured()) {
            throw new PaymentProviderNotConfiguredException('FeexPay n\'est pas configure (FEEXPAY_API_KEY / FEEXPAY_SHOP_ID).');
        }

        try {
            $response = Http::baseUrl((string) config('feexpay.base_url'))
                ->withToken((string) config('feexpay.api_key'))
                ->acceptJson()
                ->timeout(max(5, (int) config('feexpay.timeout', 20)))
                ->connectTimeout(10)
                // Lecture de statut : un nouvel essai apres coupure reseau est sans risque.
                ->retry(
                    max(1, (int) config('feexpay.retries', 2) + 1),
                    500,
                    fn ($exception) => $exception instanceof ConnectionException,
                    throw: false,
                )
                ->get('/api/transactions/public/single/status/'.rawurlencode($reference));
        } catch (ConnectionException $exception) {
            Log::warning('FeexPay injoignable (verification)', ['error' => $exception->getMessage()]);

            return FeexPayTransaction::unreachable();
        }

        return new FeexPayTransaction($response->status(), (array) ($response->json() ?? []));
    }

    /**
     * Numero beninois au format national a 10 chiffres (01XXXXXXXX), ou null.
     * Accepte l'ancien format a 8 chiffres et l'indicatif +229.
     */
    public static function nationalNumber(string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', $raw) ?? '';

        if (str_starts_with($digits, '229') && strlen($digits) > 10) {
            $digits = substr($digits, 3);
        }

        if (strlen($digits) === 8) {
            $digits = '01'.$digits;
        }

        return preg_match('/^01\d{8}$/', $digits) === 1 ? $digits : null;
    }

    /**
     * Prenom (premier mot) et nom (le reste) du compte.
     *
     * @return array{0: string, 1: string}
     */
    private function splitName(?User $user): array
    {
        $parts = preg_split('/\s+/', trim((string) ($user?->name ?? ''))) ?: [];
        $first = (string) array_shift($parts);
        $last = trim(implode(' ', $parts));

        return [$first, $last];
    }
}
