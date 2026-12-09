<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Passport;

use Illuminate\Support\Facades\Cache;
use Laravel\Passport\Guards\TokenGuard;

/**
 * Passport's bearer-token guard with two of its five per-request queries removed.
 *
 * A signed-in request reads the access token (the revocation check, whose row is reused instead of
 * being read a second time) and the user. The OAuth client row is served from the cache for a short
 * time, because it only changes when someone revokes or edits a client by hand.
 *
 * @property LookupMemoisingTokenRepository $tokens
 */
final class ApiTokenGuard extends TokenGuard
{
    public const CLIENT_CACHE_SECONDS = 60;

    protected function authenticateViaBearerToken($request)
    {
        return $this->tokens->memoisingLookups(function () use ($request) {
            if (! $psr = $this->getPsrRequestViaBearerToken($request)) {
                return null;
            }

            if (! $this->clientMayAuthenticate((string) $psr->getAttribute('oauth_client_id'))) {
                return null;
            }

            $user = $this->provider->retrieveById($psr->getAttribute('oauth_user_id') ?: null);

            if (! $user) {
                return null;
            }

            $token = $this->tokens->find($psr->getAttribute('oauth_access_token_id'));

            return $token ? $user->withAccessToken($token) : null;
        });
    }

    /**
     * Whether the token's client is active and either has no provider or uses this guard's one.
     * Only that answer is cached, never the client row, so no client secret reaches the cache.
     */
    private function clientMayAuthenticate(string $clientId): bool
    {
        /** @var array{active: bool, provider: string|null} $client */
        $client = Cache::remember(
            'auth.api-client.'.$clientId,
            self::CLIENT_CACHE_SECONDS,
            function () use ($clientId): array {
                $found = $this->clients->findActive($clientId);

                return [
                    'active' => $found !== null,
                    'provider' => $found?->provider ?: null,
                ];
            },
        );

        return $client['active']
            && ($client['provider'] === null || $client['provider'] === $this->provider->getProviderName());
    }
}
