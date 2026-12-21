<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Infrastructure\Persistence\Models\User;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Plays an assistant's side of the sign-in over HTTP, step by step as the MCP authorization
 * guide describes it: register a client, open the "Allow" page, approve, exchange the code.
 *
 * The learner's browser session is the one thing a test cannot get by asking: the "Allow" page
 * keeps its one-time token in the session, so the session cookie of the first request is sent
 * with the next.
 */
trait ConnectsAnAssistant
{
    protected const ASSISTANT_REDIRECT = 'http://localhost:33418/callback';

    /**
     * @param array<int, string> $redirectUris
     */
    protected function registerAssistant(array $redirectUris = [self::ASSISTANT_REDIRECT], string $name = 'Test assistant'): TestResponse
    {
        return $this->postJson('/oauth/register', [
            'client_name' => $name,
            'redirect_uris' => $redirectUris,
        ]);
    }

    /**
     * The whole flow for one learner: registration, the "Allow" page, approval and the token exchange.
     *
     * @return array{client_id: string, access_token: string, refresh_token: string, expires_in: int, verifier: string}
     */
    protected function connectAssistant(User $user, string $scope = 'mcp:use'): array
    {
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');

        return $this->authorizeAssistant($user, $clientId, $scope);
    }

    /**
     * One learner approving an assistant that is already registered, so two learners can share a client.
     *
     * @return array{client_id: string, access_token: string, refresh_token: string, expires_in: int, verifier: string}
     */
    protected function authorizeAssistant(User $user, string $clientId, string $scope = 'mcp:use'): array
    {
        $verifier = Str::random(64);

        $page = $this->openAllowPage($user, $clientId, $verifier, $scope);
        $page->assertOk();

        $code = $this->approve($page, $clientId);
        $tokens = $this->exchange($clientId, $code, $verifier)->assertOk()->json();

        return [
            'client_id' => $clientId,
            'access_token' => $tokens['access_token'],
            'refresh_token' => $tokens['refresh_token'],
            'expires_in' => $tokens['expires_in'],
            'verifier' => $verifier,
        ];
    }

    protected function openAllowPage(?User $user, string $clientId, string $verifier, string $scope = 'mcp:use'): TestResponse
    {
        $request = $user === null ? $this : $this->actingAs($user, 'web');

        return $request->get('/oauth/authorize?'.http_build_query($this->authorizeQuery($clientId, $verifier, $scope)));
    }

    /**
     * @return array<string, string>
     */
    protected function authorizeQuery(string $clientId, string $verifier, string $scope = 'mcp:use'): array
    {
        $query = [
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::ASSISTANT_REDIRECT,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'abc123',
        ];

        if ($scope !== '') {
            $query['scope'] = $scope;
        }

        return $query;
    }

    /**
     * Clicks "Allow" on the page and returns the authorization code the assistant is sent back with.
     */
    protected function approve(TestResponse $page, string $clientId): string
    {
        $returned = $this->submitDecision($page, $clientId, 'post');

        $returned->assertRedirect();
        parse_str((string) parse_url($returned->headers->get('Location'), PHP_URL_QUERY), $query);

        $this->assertSame('abc123', $query['state'] ?? null, 'the assistant gets its state back');
        $this->assertArrayHasKey('code', $query, (string) $returned->headers->get('Location'));

        return $query['code'];
    }

    /**
     * Clicks "Allow" (post) or "Cancel" (delete) on the page.
     */
    protected function submitDecision(TestResponse $page, string $clientId, string $method): TestResponse
    {
        $session = $page->getCookie((string) config('session.cookie'));

        return $this->withCookie((string) config('session.cookie'), $session->getValue())
            ->{$method}('/oauth/authorize', [
                'state' => '',
                'client_id' => $clientId,
                'auth_token' => $page->viewData('authToken'),
            ]);
    }

    protected function exchange(string $clientId, string $code, string $verifier): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $clientId,
            'redirect_uri' => self::ASSISTANT_REDIRECT,
            'code_verifier' => $verifier,
            'code' => $code,
        ], ['Accept' => 'application/json']);
    }

    protected function refresh(string $clientId, string $refreshToken): TestResponse
    {
        return $this->post('/oauth/token', [
            'grant_type' => 'refresh_token',
            'client_id' => $clientId,
            'refresh_token' => $refreshToken,
        ], ['Accept' => 'application/json']);
    }

    /**
     * One JSON-RPC call to a signed-in MCP server with a Bearer token. The guards keep the user of
     * the previous request, so a test that switches tokens starts each call with fresh ones.
     *
     * @param array<string, mixed> $params
     */
    protected function mcpCall(string $path, ?string $token, string $method, array $params = []): TestResponse
    {
        $this->forgetThePreviousRequest();

        $request = $token === null ? $this : $this->withToken($token);

        return $request->postJson($path, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params === [] ? (object) [] : $params,
        ], ['Accept' => 'application/json, text/event-stream']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function callTool(?string $token, string $tool, array $arguments = [], string $path = '/mcp/my-study'): TestResponse
    {
        return $this->mcpCall($path, $token, 'tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? (object) [] : $arguments]);
    }

    /**
     * A test runs every request in one application, which production never does: the guards keep
     * their user, `Once` keeps its results, and each route keeps the controller it built first, with
     * the current-user provider that was injected into it. A test that signs in as someone else
     * between requests has to drop all three.
     */
    protected function forgetThePreviousRequest(): void
    {
        $this->app->make('auth')->forgetGuards();
        Once::flush();

        foreach ($this->app->make('router')->getRoutes() as $route) {
            $route->flushController();
        }
    }

    protected function frontendUrl(): string
    {
        return rtrim((string) config('app.frontend_url'), '/');
    }
}
