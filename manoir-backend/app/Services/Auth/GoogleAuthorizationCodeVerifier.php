<?php

namespace App\Services\Auth;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Exchanges a single-use OAuth code for an ID token without exposing the
 * OAuth secret to the browser.
 */
class GoogleAuthorizationCodeVerifier
{
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';

    public function __construct(private readonly GoogleIdTokenVerifier $idTokens) {}

    /**
     * @return array{sub: string, email: string, name: string|null}|null
     */
    public function verify(string $code): ?array
    {
        $clientId = (string) config('services.google.client_id');
        $clientSecret = (string) config('services.google.client_secret');
        $redirectUri = (string) config('services.google.redirect_uri');

        if ($code === '' || strlen($code) > 4096 || $clientId === '' || $clientSecret === '' || $redirectUri === '') {
            return null;
        }

        try {
            $response = Http::asForm()
                ->timeout(5)
                ->post(self::TOKEN_URL, [
                    'code' => $code,
                    'client_id' => $clientId,
                    'client_secret' => $clientSecret,
                    'redirect_uri' => $redirectUri,
                    'grant_type' => 'authorization_code',
                ]);
        } catch (Throwable $exception) {
            Log::warning('Google authorization-code exchange failed.', ['reason' => $exception->getMessage()]);

            return null;
        }

        if (! $response->successful() || ! is_string($response->json('id_token'))) {
            return null;
        }

        return $this->idTokens->verify((string) $response->json('id_token'));
    }
}
