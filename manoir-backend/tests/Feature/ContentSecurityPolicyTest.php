<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Gate;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class ContentSecurityPolicyTest extends TestCase
{
    public function test_les_balises_de_la_page_d_accueil_portent_le_nonce_de_l_en_tete(): void
    {
        $this->assertInlineTagsCarryNonce($this->get('/')->assertOk());
    }

    public function test_la_documentation_swagger_porte_le_nonce_de_l_en_tete(): void
    {
        Gate::define('viewSwaggerUI', fn ($user = null): bool => true);

        $this->assertInlineTagsCarryNonce($this->get('/swagger')->assertOk());
    }

    public function test_une_page_d_erreur_porte_le_nonce_de_l_en_tete(): void
    {
        $this->assertInlineTagsCarryNonce($this->get('/swagger')->assertForbidden());
    }

    public function test_le_nonce_change_a_chaque_requete(): void
    {
        $first = $this->nonceOf($this->get('/'));
        $this->app->forgetScopedInstances();

        $this->assertNotSame($first, $this->nonceOf($this->get('/')));
    }

    public function test_l_api_garde_sa_politique_sans_nonce(): void
    {
        $policy = (string) $this->getJson('/api/admin/stats')->headers->get('Content-Security-Policy');

        $this->assertStringContainsString("default-src 'none'", $policy);
        $this->assertStringNotContainsString('nonce-', $policy);
    }

    private function assertInlineTagsCarryNonce(TestResponse $response): void
    {
        $nonce = $this->nonceOf($response);

        preg_match_all('/<(?:script|style)\b[^>]*>/', (string) $response->getContent(), $tags);

        $this->assertNotEmpty($tags[0]);

        foreach ($tags[0] as $tag) {
            $this->assertStringContainsString('nonce="'.$nonce.'"', $tag);
        }
    }

    private function nonceOf(TestResponse $response): string
    {
        $policy = (string) $response->headers->get('Content-Security-Policy');

        $this->assertStringNotContainsString('unsafe-inline', $policy);
        $this->assertSame(1, preg_match("/script-src [^;]*'nonce-([^']+)'/", $policy, $matches), $policy);
        $this->assertStringContainsString("'nonce-{$matches[1]}'", (string) strstr($policy, 'style-src'));

        return $matches[1];
    }
}
