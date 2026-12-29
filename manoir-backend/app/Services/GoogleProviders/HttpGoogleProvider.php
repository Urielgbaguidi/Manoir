<?php

declare(strict_types=1);

namespace App\Services\GoogleProviders;

use App\Contracts\Services\GoogleProvider;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Google Identity Services.
 *
 * Le jeton d'identite est verifie localement : signature RS256 contre les cles
 * publiques de Google, emetteur, audience (notre identifiant client),
 * expiration et email verifie. Aucune confiance n'est accordee a ce que le
 * navigateur affirme en dehors du jeton signe.
 */
final readonly class HttpGoogleProvider implements GoogleProvider
{
    private const JWKS_URL = 'https://www.googleapis.com/oauth2/v3/certs';

    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /**
     * Adresse de retour imposee par Google quand le code vient de la fenetre
     * (popup) de Google Identity Services : jamais l'adresse du site.
     */
    private const POPUP_REDIRECT_URI = 'postmessage';

    private const ISSUERS = ['accounts.google.com', 'https://accounts.google.com'];

    /** Tolerance d'horloge avec Google, en secondes. */
    private const LEEWAY_SECONDS = 60;

    private const MAX_LENGTH = 4096;

    /** Le secret OAuth reste sur le serveur : le navigateur n'envoie que le code. */
    public function identityFromCode(string $code): ?array
    {
        if ($code === '' || strlen($code) > self::MAX_LENGTH) {
            return null;
        }

        $clientSecret = config('services.google.client_secret');
        assert(is_string($clientSecret));

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post(self::TOKEN_URL, [
                    'code' => $code,
                    'client_id' => $this->clientId(),
                    'client_secret' => $clientSecret,
                    'redirect_uri' => self::POPUP_REDIRECT_URI,
                    'grant_type' => 'authorization_code',
                ]);
        } catch (Throwable $exception) {
            Log::warning('Echange du code OAuth Google impossible.', ['reason' => $exception->getMessage()]);

            return null;
        }

        $credential = $response->json('id_token');

        if (! $response->successful() || ! is_string($credential)) {
            // Raison donnee par Google (code expire ou deja utilise, client
            // refuse...) : sans elle, l'echec est impossible a diagnostiquer.
            Log::warning('Code OAuth Google refusé.', [
                'status' => $response->status(),
                'error' => $response->json('error'),
                'description' => $response->json('error_description'),
            ]);

            return null;
        }

        return $this->identityFromCredential($credential);
    }

    public function identityFromCredential(string $credential): ?array
    {
        if ($credential === '' || strlen($credential) > self::MAX_LENGTH) {
            return null;
        }

        $claims = $this->signedClaims($credential);

        if ($claims === null) {
            return null;
        }

        if (! in_array($claims['iss'] ?? null, self::ISSUERS, true)) {
            Log::warning('Jeton d\'identité Google refusé.', ['reason' => 'émetteur inattendu']);

            return null;
        }

        if (($claims['aud'] ?? null) !== $this->clientId()) {
            Log::warning('Jeton d\'identité Google refusé.', ['reason' => 'audience différente de GOOGLE_CLIENT_ID']);

            return null;
        }

        if (! in_array($claims['email_verified'] ?? false, [true, 'true'], true)) {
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
     * Contenu du jeton, ou null si Google ne l'a pas signe ou s'il a expire.
     *
     * @return array<string, mixed>|null
     */
    private function signedClaims(string $credential): ?array
    {
        try {
            $keys = JWK::parseKeySet($this->publicKeys(), 'RS256');
        } catch (Throwable $exception) {
            Log::error('Impossible de charger les clés publiques Google.', ['reason' => $exception->getMessage()]);

            return null;
        }

        // Google date le jeton a sa propre heure : une horloge locale en retard
        // d'une seconde le rejetait (« iat prior to »). Tolerance limitee a
        // cette verification, puis remise a sa valeur.
        $previousLeeway = JWT::$leeway;

        try {
            JWT::$leeway = self::LEEWAY_SECONDS;

            return (array) JWT::decode($credential, $keys);
        } catch (Throwable $exception) {
            // Signature, cle inconnue ou horloge decalee (« prior to »,
            // « expired ») : la raison seule, jamais le jeton.
            Log::warning('Jeton d\'identité Google refusé.', ['reason' => $exception->getMessage()]);

            return null;
        } finally {
            JWT::$leeway = $previousLeeway;
        }
    }

    private function clientId(): string
    {
        $clientId = config('services.google.client_id');
        assert(is_string($clientId));

        return $clientId;
    }

    /**
     * Cles publiques de Google, mises en cache une heure (Google les fait
     * tourner regulierement mais publie les nouvelles a l'avance).
     *
     * @return array<string, mixed>
     */
    private function publicKeys(): array
    {
        return Cache::remember('google-oauth-jwks', 3600, fn (): array => Http::timeout(5)->get(self::JWKS_URL)->throw()->json());
    }
}
