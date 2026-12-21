<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ConnectsAnAssistant;
use Tests\TestCase;

/**
 * AC-3 and AC-6: how an assistant finds the sign-in, and who may register.
 *
 * The session cookie belongs to the website's host (ADR 0004), so every address the assistant is
 * given for signing in is the website's, whichever host answered the request. The website's nginx
 * hands these requests to the backend under the backend's own Host header.
 */
final class OAuthDiscoveryTest extends TestCase
{
    use ConnectsAnAssistant;
    use RefreshDatabase;

    private const WEBSITE = 'https://site.example';

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.frontend_url' => self::WEBSITE, 'mcp.authorization_server' => self::WEBSITE]);
    }

    public function test_a_call_without_a_token_gets_401_and_a_header_pointing_at_the_resource_metadata(): void
    {
        $response = $this->mcpCall('/mcp/my-study', null, 'tools/list')->assertUnauthorized();

        $header = (string) $response->headers->get('WWW-Authenticate');

        $this->assertStringStartsWith('Bearer', $header);
        $this->assertStringContainsString('resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp/my-study"', $header);
    }

    public function test_the_resource_metadata_names_the_server_and_the_website_as_authorization_server(): void
    {
        $metadata = $this->getJson('/.well-known/oauth-protected-resource/mcp/my-study')->assertOk()->json();

        $this->assertSame('http://localhost/mcp/my-study', $metadata['resource']);
        $this->assertSame([self::WEBSITE], $metadata['authorization_servers']);
        $this->assertSame(['mcp:use'], $metadata['scopes_supported']);
    }

    public function test_every_address_in_the_authorization_server_metadata_is_the_websites_whichever_host_answers(): void
    {
        foreach (['http://localhost', 'http://api.internal.test', 'http://host.docker.internal:8080'] as $host) {
            foreach (['/.well-known/oauth-authorization-server', '/.well-known/oauth-authorization-server/mcp/my-study'] as $path) {
                $metadata = $this->getJson($host.$path)->assertOk()->json();

                $this->assertSame(self::WEBSITE, $metadata['issuer']);
                $this->assertSame(self::WEBSITE.'/oauth/authorize', $metadata['authorization_endpoint']);
                $this->assertSame(self::WEBSITE.'/oauth/token', $metadata['token_endpoint']);
                $this->assertSame(self::WEBSITE.'/oauth/register', $metadata['registration_endpoint']);
                $this->assertSame(['S256'], $metadata['code_challenge_methods_supported']);
                $this->assertSame(['authorization_code', 'refresh_token'], $metadata['grant_types_supported']);
                $this->assertSame(['mcp:use'], $metadata['scopes_supported']);

                $addresses = array_filter($metadata, static fn ($value): bool => is_string($value) && str_starts_with($value, 'http'));
                foreach ($addresses as $key => $address) {
                    $this->assertStringStartsWith(self::WEBSITE, $address, "{$key} answered by {$host}");
                }
            }
        }
    }

    // ------------------------------------------------------------------ registration

    /**
     * @return array<string, array{string}>
     */
    public static function allowedRedirects(): array
    {
        return [
            'localhost with a port' => ['http://localhost:33418/callback'],
            'localhost without a port' => ['http://localhost/callback'],
            'loopback address' => ['http://127.0.0.1:8123/callback'],
            'loopback IPv6' => ['http://[::1]:8123/callback'],
            'claude.ai' => ['https://claude.ai/api/mcp/auth_callback'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('allowedRedirects')]
    public function test_an_assistant_may_register_a_redirect_on_claude_or_the_learners_own_computer(string $redirect): void
    {
        $response = $this->registerAssistant([$redirect])->assertCreated();

        $this->assertNotEmpty($response->json('client_id'));
        $this->assertSame([$redirect], $response->json('redirect_uris'));
        $this->assertSame('none', $response->json('token_endpoint_auth_method'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function refusedRedirects(): array
    {
        return [
            'another site' => ['https://evil.example/callback'],
            'another site over http' => ['http://evil.example/callback'],
            'a look-alike of claude.ai' => ['https://claude.ai.evil.example/callback'],
            'claude.ai as a user name' => ['https://claude.ai@evil.example/callback'],
            'a look-alike of localhost' => ['http://localhost.evil.example/callback'],
            'localhost as a user name' => ['http://localhost:@evil.example/callback'],
            'loopback as a user name' => ['http://127.0.0.1:80@evil.example/callback'],
            'claude.ai without TLS' => ['http://claude.ai/callback'],
            'localhost over TLS' => ['https://localhost/callback'],
            'an app scheme' => ['cursor://anysphere.cursor/callback'],
            'a script' => ['javascript:alert(1)'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedRedirects')]
    public function test_a_redirect_outside_the_allowed_ones_is_rejected_with_400(string $redirect): void
    {
        $this->registerAssistant([$redirect])
            ->assertStatus(400)
            ->assertJsonPath('error', 'invalid_redirect_uri');
    }

    public function test_one_bad_redirect_among_good_ones_rejects_the_whole_registration(): void
    {
        $this->registerAssistant([self::ASSISTANT_REDIRECT, 'https://evil.example/callback'])->assertStatus(400);
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    public function test_too_many_registrations_from_one_address_get_429_and_another_address_is_unaffected(): void
    {
        config(['study_mcp.register_per_hour' => 3]);

        foreach (range(1, 3) as $attempt) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->postJson('/oauth/register', [
                'client_name' => 'Assistant',
                'redirect_uris' => [self::ASSISTANT_REDIRECT],
            ])->assertCreated();
        }

        $rejected = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->postJson('/oauth/register', [
            'client_name' => 'Assistant',
            'redirect_uris' => [self::ASSISTANT_REDIRECT],
        ]);

        $rejected->assertStatus(429);
        $this->assertTrue($rejected->headers->has('Retry-After'));

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.51'])->postJson('/oauth/register', [
            'client_name' => 'Assistant',
            'redirect_uris' => [self::ASSISTANT_REDIRECT],
        ])->assertCreated();
    }

    public function test_a_registration_without_redirects_is_rejected(): void
    {
        $this->postJson('/oauth/register', ['client_name' => 'Assistant'])->assertStatus(400);
        $this->assertDatabaseCount('oauth_clients', 0);
    }

    public function test_a_registered_client_is_public_and_can_ask_for_the_assistant_scope(): void
    {
        $id = (string) $this->registerAssistant()->assertCreated()->json('client_id');

        $client = app(\Laravel\Passport\ClientRepository::class)->find($id);

        $this->assertFalse($client->confidential(), 'an assistant cannot keep a secret');
        $this->assertSame(['authorization_code'], array_values(array_diff($client->grant_types, ['refresh_token'])));
        $this->assertTrue($client->hasScope('mcp:use'));
    }
}
