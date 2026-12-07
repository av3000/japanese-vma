<?php

declare(strict_types=1);

namespace Tests\Unit\Http\Middleware;

use App\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

class TrustProxiesTest extends TestCase
{
    public function test_an_extra_trusted_range_lets_the_visitor_address_come_through(): void
    {
        config(['trustedproxy.proxies_extra' => ['203.0.113.0/24']]);

        $request = $this->resolveThrough('10.0.0.5', '198.51.100.7, 203.0.113.9');

        $this->assertSame('198.51.100.7', $request->ip());
    }

    public function test_without_extra_ranges_the_last_chain_entry_is_the_client(): void
    {
        config(['trustedproxy.proxies_extra' => []]);

        $request = $this->resolveThrough('10.0.0.5', '198.51.100.7, 203.0.113.9');

        $this->assertSame('203.0.113.9', $request->ip());
    }

    public function test_a_forged_entry_from_an_untrusted_range_is_not_believed(): void
    {
        config(['trustedproxy.proxies_extra' => ['203.0.113.0/24']]);

        // The forged entry is the leftmost one; the rightmost untrusted address is the real client.
        $request = $this->resolveThrough('10.0.0.5', '1.1.1.1, 198.51.100.7, 203.0.113.9');

        $this->assertSame('198.51.100.7', $request->ip());
    }

    private function resolveThrough(string $remoteAddr, string $forwardedFor): Request
    {
        $request = Request::create('/api/v1/me', 'GET', server: [
            'REMOTE_ADDR' => $remoteAddr,
            'HTTP_X_FORWARDED_FOR' => $forwardedFor,
        ]);

        (new TrustProxies)->handle($request, static fn (Request $request) => response('ok'));

        return $request;
    }
}
