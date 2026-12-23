<?php

namespace App\Services\Auth;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Verifie localement un jeton d'identite Google (Google Identity Services).
 *
 * Signature RS256 contre les cles publiques de Google, emetteur, audience
 * (notre identifiant client), expiration et email verifie. Aucune confiance
 * n'est accordee a ce que le navigateur affirme en dehors du jeton signe.
 */
class GoogleIdTokenVerifier
{
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /** Tolerance d'horloge avec Google, en secondes. */
    private const LEEWAY_SECONDS = 60;

    /**
     * @return array{sub: string, email: string, name: string|null}|null
     */
    public function verify(string $credential): ?array
    {
        $clientId = (string) config('services.google.client_id');

        if ($clientId === '' || $credential === '' || strlen($credential) > 4096) {
            return null;
        }

        try {
            $keys = JWK::parseKeySet($this->jwks(), 'RS256');
        } catch (Throwable $exception) {
            Log::error('Impossible de charger les clés publiques Google.', [
                'reason' => $exception->getMessage(),
            ]);

            return null;
        }

        // Google date le jeton a sa propre heure : une horloge locale en retard
        // d'une seconde le rejetait (« iat prior to »). Tolerance limitee a
        // cette verification, puis remise a sa valeur.
        $previousLeeway = JWT::$leeway;

        try {
            JWT::$leeway = self::LEEWAY_SECONDS;
            $claims = (array) JWT::decode($credential, $keys);
        } catch (Throwable $exception) {
            // Signature, cle inconnue ou horloge decalee (« prior to »,
            // « expired ») : la raison seule, jamais le jeton.
            Log::warning('Jeton d\'identité Google refusé.', ['reason' => $exception->getMessage()]);

            return null;
        } finally {
            JWT::$leeway = $previousLeeway;
        }

        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            Log::warning('Jeton d\'identité Google refusé.', ['reason' => 'émetteur inattendu']);

            return null;
        }

        if (($claims['aud'] ?? null) !== $clientId) {
            Log::warning('Jeton d\'identité Google refusé.', ['reason' => 'audience différente de GOOGLE_CLIENT_ID']);

            return null;
        }

        $emailVerified = $claims['email_verified'] ?? false;
        if (! ($emailVerified === true || $emailVerified === 'true')) {
            Log::warning('Jeton d\'identité Google refusé.', ['reason' => 'adresse non vérifiée par Google']);

            return null;
        }

        if (empty($claims['sub']) || empty($claims['email'])) {
            return null;
        }

        return [
            'sub' => (string) $claims['sub'],
            'email' => strtolower((string) $claims['email']),
            'name' => isset($claims['name']) ? (string) $claims['name'] : null,
        ];
    }

    /**
     * Cles publiques de Google, mises en cache une heure (Google les fait
     * tourner regulierement mais publie les nouvelles a l'avance).
     *
     * @return array<string, mixed>
     */
    private function jwks(): array
    {
        return Cache::remember('google-oauth-jwks', 3600, function () {
            return Http::timeout(5)->get(self::JWKS_URL)->throw()->json();
        });
    }
}
