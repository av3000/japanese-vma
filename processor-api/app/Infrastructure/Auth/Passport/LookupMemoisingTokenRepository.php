<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Passport;

use Closure;
use Laravel\Passport\Token;
use Laravel\Passport\TokenRepository;

/**
 * Passport reads the same `oauth_access_tokens` row twice while it authenticates one bearer token:
 * once to check the token is not revoked, and again to attach the token to the user.
 *
 * Inside `memoisingLookups()` the first read is kept for the second one. Outside it nothing is kept,
 * so a request always reads the row afresh and a revoked token is refused on the very next request.
 */
final class LookupMemoisingTokenRepository extends TokenRepository
{
    /** @var array<string, Token|null>|null */
    private ?array $lookups = null;

    public function find($id)
    {
        if ($this->lookups === null) {
            return parent::find($id);
        }

        $key = (string) $id;

        if (! array_key_exists($key, $this->lookups)) {
            $this->lookups[$key] = parent::find($id);
        }

        return $this->lookups[$key];
    }

    /**
     * @template TReturn
     *
     * @param Closure(): TReturn $callback
     *
     * @return TReturn
     */
    public function memoisingLookups(Closure $callback): mixed
    {
        $this->lookups = [];

        try {
            return $callback();
        } finally {
            $this->lookups = null;
        }
    }
}
