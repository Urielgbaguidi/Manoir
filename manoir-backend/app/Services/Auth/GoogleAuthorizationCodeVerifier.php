<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Echange le code OAuth a usage unique recu du navigateur contre un jeton
 * d'identite Google. Le secret OAuth reste sur le serveur.
 */
class GoogleAuthorizationCodeVerifier
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    /**
     * Adresse de retour imposee par Google quand le code vient de la fenetre
     * (popup) de Google Identity Services : jamais l'adresse du site.
     */
    private const POPUP_REDIRECT_URI = 'postmessage';

    public function __construct(private readonly GoogleIdTokenVerifier $idTokens) {}

    /**
     * @return array{sub: string, email: string, name: string|null}|null
     */
    public function verify(string $code): ?array
    {
        $clientId = (string) config('services.google.client_id');
        $clientSecret = (string) config('services.google.client_secret');

        if ($code === '' || strlen($code) > 4096 || $clientId === '' || $clientSecret === '') {
            return null;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post(self::TOKEN_URL, [
                    'code' => $code,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'redirect_uri' => self::POPUP_REDIRECT_URI,
                    'grant_type' => 'authorization_code',
                ]);
        } catch (Throwable $exception) {
            Log::warning('Echange du code OAuth Google impossible.', ['reason' => $exception->getMessage()]);

            return null;
        }

        if (! $response->successful() || ! is_string($response->json('id_token'))) {
            // Raison donnee par Google (code expire ou deja utilise, client
            // refuse...) : sans elle, l'echec est impossible a diagnostiquer.
            Log::warning('Code OAuth Google refusé.', [
                'status' => $response->status(),
                'error' => $response->json('error'),
                'description' => $response->json('error_description'),
            ]);

            return null;
        }

        return $this->idTokens->verify((string) $response->json('id_token'));
    }
}
