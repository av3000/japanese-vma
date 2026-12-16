<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Passport;

use Exception;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Cache;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Guards\TokenGuard;

/**
 * Passport's bearer-token guard with the OAuth client row served from the cache.
 *
 * Passport reads the access token once (the revocation check, inside the OAuth server) and attaches
 * it to the user without a second read, so a signed-in request costs the token and the user. The
 * client row is the only lookup left to save: it changes only when someone revokes or edits a
 * client by hand, so it is cached for a short time.
 *
 * Because the client row is not loaded here, the guard never calls `setClient()`: `client()` is not
 * supported on the `api` guard and would read the client row afresh, past the cache. Nothing in
 * the application asks for the request's client.
 *
 * The class serves two guards that keep the two kinds of token apart. A token given to an AI
 * assistant carries the `mcp:use` scope; a personal access token never does.
 *
 * - `api` (every v1 route and broadcast authorisation) refuses an assistant's token: one that
 *   carries `mcp:use`, and one issued to an assistant's client that asked for no scope at all.
 * - `mcp` (the signed-in MCP server) accepts only a token that carries `mcp:use`. The scope is
 *   matched as a whole word, because a wildcard (`*`) token passes Passport's own scope check.
 *
 * Neither guard reads the website's `laravel_token` cookie: the `mcp` guard has no use for it and
 * the website signs in with its session (ADR 0004).
 */
final class ApiTokenGuard extends TokenGuard
{
    public const CLIENT_CACHE_SECONDS = 60;

    public const ASSISTANT_SCOPE = 'mcp:use';

    private bool $assistantsOnly = false;

    /**
     * Makes this the guard of the signed-in MCP server: it accepts assistants' tokens and nothing else.
     */
    public function acceptAssistantsOnly(): self
    {
        $this->assistantsOnly = true;

        return $this;
    }

    protected function authenticateViaCookie(): ?Authenticatable
    {
        return null;
    }

    protected function authenticateViaBearerToken(): ?Authenticatable
    {
        if (! $psr = $this->getPsrRequestViaBearerToken()) {
            return null;
        }

        $clientId = (string) $psr->getAttribute('oauth_client_id');
        $userId = $psr->getAttribute('oauth_user_id');
        $client = $this->clientRules($clientId);

        if (! $client['active']) {
            return null;
        }

        $scopes = (array) $psr->getAttribute('oauth_scopes');

        if (in_array(self::ASSISTANT_SCOPE, $scopes, true) !== $this->assistantsOnly) {
            return null;
        }

        // An assistant's client that asked for no scope gets a token with none. It must not pass for a
        // personal access token on the `api` guard, and it carries no `mcp:use` for the `mcp` guard.
        if (! $this->assistantsOnly && $client['assistant']) {
            return null;
        }

        // A personal access token that was given `mcp:use` still comes from the personal access client,
        // not from an assistant's, so the `mcp` guard refuses it.
        if ($this->assistantsOnly && ! $client['assistant']) {
            return null;
        }

        if ($client['provider'] !== null && $client['provider'] !== $this->provider->getProviderName()) {
            return null;
        }

        // A client-credentials token carries the client's id where a user's id would be. With
        // integer client ids that id can belong to a real user, so such a token never signs anyone in.
        if (empty($userId) || ((string) $userId === $clientId && $client['clientCredentials'])) {
            return null;
        }

        try {
            $user = $this->provider->retrieveById($userId);
        } catch (Exception) {
            return null;
        }

        return $user?->withAccessToken(AccessToken::fromPsrRequest($psr));
    }

    /**
     * What the guard needs to know about a token's client. Only these answers are cached, never the
     * client row, so no client secret reaches the cache.
     *
     * The key carries a version: while a deploy runs, the release before this one reads the cache
     * too, and it keeps its own `v2` entries of another shape.
     *
     * @return array{active: bool, provider: string|null, clientCredentials: bool, assistant: bool}
     */
    private function clientRules(string $clientId): array
    {
        return Cache::remember(
            'auth.api-client.v3.'.$clientId,
            self::CLIENT_CACHE_SECONDS,
            function () use ($clientId): array {
                $client = $this->clients->findActive($clientId);

                return [
                    'active' => $client !== null,
                    'provider' => $client?->provider ?: null,
                    'clientCredentials' => $client?->hasGrantType('client_credentials') ?? false,
                    // Only an assistant registers as a public client that signs in with an authorization code.
                    'assistant' => $client !== null && ! $client->confidential() && $client->hasGrantType('authorization_code'),
                ];
            },
        );
    }
}
