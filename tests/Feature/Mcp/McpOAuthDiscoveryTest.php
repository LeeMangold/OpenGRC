<?php

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The OAuth discovery documents MCP clients read before connecting.
 *
 * laravel/mcp serves them; routes/ai.php wraps them in the api and McpEnabled
 * middleware and names our registration controller mcp.oauth.register so the
 * registration_endpoint is advertised.
 */
class McpOAuthDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        setting(['mcp.enabled' => true]);
    }

    public function test_authorization_server_metadata_supports_public_mcp_clients(): void
    {
        foreach (['/.well-known/oauth-authorization-server', '/.well-known/oauth-authorization-server/mcp/opengrc'] as $uri) {
            $response = $this->getJson($uri);

            $response->assertOk()
                ->assertJsonPath('issuer', url('/'))
                ->assertJsonPath('authorization_endpoint', route('passport.authorizations.authorize'))
                ->assertJsonPath('token_endpoint', route('passport.token'))
                ->assertJsonPath('registration_endpoint', url('oauth/register'))
                ->assertJsonPath('code_challenge_methods_supported', ['S256'])
                ->assertJsonPath('scopes_supported', ['mcp:use']);

            $this->assertContains('none', $response->json('token_endpoint_auth_methods_supported'), $uri);
        }
    }

    public function test_protected_resource_metadata_points_at_the_authorization_server(): void
    {
        $this->getJson('/.well-known/oauth-protected-resource/mcp/opengrc')
            ->assertOk()
            ->assertJsonPath('resource', url('mcp/opengrc'))
            ->assertJsonPath('authorization_servers', [url('/')])
            ->assertJsonPath('scopes_supported', ['mcp:use']);
    }

    public function test_discovery_is_rate_limited(): void
    {
        $this->getJson('/.well-known/oauth-authorization-server')
            ->assertOk()
            ->assertHeader('X-RateLimit-Limit');
    }

    public function test_discovery_is_unavailable_when_mcp_is_disabled(): void
    {
        setting(['mcp.enabled' => false]);

        $this->getJson('/.well-known/oauth-authorization-server')->assertStatus(503);
        $this->getJson('/.well-known/oauth-protected-resource/mcp/opengrc')->assertStatus(503);
        $this->postJson('/oauth/register', [])->assertStatus(503);
    }
}
