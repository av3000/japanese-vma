<?php

declare(strict_types=1);

namespace Tests\Feature\Auth\Concerns;

use App\Http\Middleware\VerifyCsrfToken;
use Illuminate\Testing\TestResponse;

/**
 * Lets a feature test behave like the website: requests come from an origin Sanctum treats as its
 * own frontend, and the session and CSRF cookies from one response ride along on the next request.
 * Call `carrySessionFrom` after every response whose cookies the next request should send.
 */
trait InteractsWithSessionCookie
{
    /**
     * The encrypted XSRF-TOKEN cookie value last carried from a response, which is exactly what the
     * website's HTTP client copies into the `X-XSRF-TOKEN` header.
     */
    private ?string $carriedXsrfToken = null;

    protected function asWebsite(): static
    {
        return $this->withHeaders([
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000',
        ])->withCredentials();
    }

    /**
     * Replay the session and CSRF cookies a response set on the following requests.
     *
     * The auth guards are dropped so the next request reads the session again instead of reusing the
     * user the previous request left in the guard's memory, as a real second request would.
     */
    protected function carrySessionFrom(TestResponse $response): static
    {
        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === config('session.cookie')) {
                $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
            }

            if ($cookie->getName() === 'XSRF-TOKEN') {
                $this->carriedXsrfToken = $cookie->getValue();
                $this->withUnencryptedCookie($cookie->getName(), $cookie->getValue());
            }
        }

        $this->app['auth']->forgetGuards();

        // The session store lives for the whole test, unlike a real request. Emptying its in-memory
        // attributes makes a request that does not start the session see no signed-in user, while a
        // request that does start it reloads what the session handler stored.
        $this->app['session.store']->flush();

        return $this;
    }

    /**
     * Send the carried CSRF token in the `X-XSRF-TOKEN` header, as the website does on every write.
     */
    protected function withCarriedXsrfHeader(): static
    {
        return $this->withHeader('X-XSRF-TOKEN', (string) $this->carriedXsrfToken);
    }

    /**
     * Make cookie-authenticated requests enforce CSRF protection, which the framework skips while
     * unit tests run.
     */
    protected function enforceCsrfProtection(): void
    {
        $this->app->bind(VerifyCsrfToken::class, static fn ($app): VerifyCsrfToken => new class($app, $app['encrypter']) extends VerifyCsrfToken
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }
}
