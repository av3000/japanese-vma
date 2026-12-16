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
 */
final class ApiTokenGuard extends TokenGuard
{
    public const CLIENT_CACHE_SECONDS = 60;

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
     * @return array{active: bool, provider: string|null, clientCredentials: bool}
     */
    private function clientRules(string $clientId): array
    {
        return Cache::remember(
            'auth.api-client.v2.'.$clientId,
            self::CLIENT_CACHE_SECONDS,
            function () use ($clientId): array {
                $client = $this->clients->findActive($clientId);

                return [
                    'active' => $client !== null,
                    'provider' => $client?->provider ?: null,
                    'clientCredentials' => $client?->hasGrantType('client_credentials') ?? false,
                ];
            },
        );
    }
}
