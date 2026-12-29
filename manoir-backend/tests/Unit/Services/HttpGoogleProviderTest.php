<?php

namespace Tests\Unit\Services;

use App\Services\GoogleProviders\HttpGoogleProvider;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Jeton d'identite Google verifie localement : aucun appel reel. */
class HttpGoogleProviderTest extends TestCase
{
    private const IDENTITY = ['sub' => '109876543210', 'email' => 'awa@gmail.com', 'name' => 'Awa Kone'];

    private string $privateKey;

    protected function setUp(): void
    {
        parent::setUp();

        // Cle RSA de test qui joue le role de Google : elle signe les jetons,
        // sa partie publique est servie comme JWKS factice.
        $this->privateKey = (string) file_get_contents(base_path('tests/Fixtures/google-test-private-key.pem'));
        $details = openssl_pkey_get_details(openssl_pkey_get_private($this->privateKey));

        Cache::flush();
        config(['services.google.client_id' => 'manoir.apps.googleusercontent.com', 'services.google.client_secret' => 'secret-de-test']);
        Http::preventStrayRequests();
        Http::fake([
            'https://www.googleapis.com/oauth2/v3/certs' => Http::response(['keys' => [[
                'kty' => 'RSA',
                'alg' => 'RS256',
                'use' => 'sig',
                'kid' => 'test-key',
                'n' => JWT::urlsafeB64Encode($details['rsa']['n']),
                'e' => JWT::urlsafeB64Encode($details['rsa']['e']),
            ]]]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function credential(array $overrides = []): string
    {
        return JWT::encode(array_merge([
            'iss' => 'https://accounts.google.com',
            'aud' => 'manoir.apps.googleusercontent.com',
            'sub' => '109876543210',
            'email' => 'Awa@gmail.com',
            'email_verified' => true,
            'name' => 'Awa Kone',
            'iat' => time(),
            'exp' => time() + 600,
        ], $overrides), $this->privateKey, 'RS256', 'test-key');
    }

    public function test_un_jeton_signe_par_google_donne_l_identite(): void
    {
        $this->assertSame(self::IDENTITY, (new HttpGoogleProvider)->identityFromCredential($this->credential()));
    }

    public function test_un_code_oauth_est_echange_avec_le_secret_du_serveur(): void
    {
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['id_token' => $this->credential()])]);

        $this->assertSame(self::IDENTITY, (new HttpGoogleProvider)->identityFromCode('code-a-usage-unique'));

        Http::assertSent(fn ($request) => $request->url() === 'https://oauth2.googleapis.com/token'
            && $request['code'] === 'code-a-usage-unique'
            && $request['client_secret'] === 'secret-de-test'
            && $request['redirect_uri'] === 'postmessage'
            && $request['grant_type'] === 'authorization_code');
    }

    public function test_un_code_oauth_refuse_ne_donne_aucune_identite(): void
    {
        Http::fake(['https://oauth2.googleapis.com/token' => Http::response(['error' => 'invalid_grant'], 400)]);

        $this->assertNull((new HttpGoogleProvider)->identityFromCode('code-expire'));
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function jetonsRefuses(): array
    {
        return [
            'autre application' => [['aud' => 'autre-app.apps.googleusercontent.com']],
            'email non verifie' => [['email_verified' => false]],
            'emis loin dans le futur' => [['iat' => time() + 6000]],
            'expire' => [['exp' => time() - 3600, 'iat' => time() - 7200]],
            'mauvais emetteur' => [['iss' => 'https://pirate.example']],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('jetonsRefuses')]
    public function test_un_jeton_douteux_est_refuse(array $overrides): void
    {
        $this->assertNull((new HttpGoogleProvider)->identityFromCredential($this->credential($overrides)));
    }

    public function test_un_jeton_date_quelques_secondes_dans_le_futur_est_accepte(): void
    {
        // Horloge du serveur un peu en retard sur celle de Google.
        $this->assertSame(self::IDENTITY, (new HttpGoogleProvider)->identityFromCredential($this->credential(['iat' => time() + 5])));
        $this->assertSame(0, JWT::$leeway);
    }
}
