<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The direct caller is always trusted, plus the configured extra ranges (the frontend nginx's
     * egress addresses), so the client address is the entry before the last trusted proxy.
     *
     * @return array<int, string>
     */
    protected function proxies()
    {
        return ['REMOTE_ADDR', ...config('trustedproxy.proxies_extra', [])];
    }

    /**
     * The headers that should be used to detect proxies.
     *
     * @var int
     */
    protected $headers =
        Request::HEADER_X_FORWARDED_FOR |
        Request::HEADER_X_FORWARDED_HOST |
        Request::HEADER_X_FORWARDED_PORT |
        Request::HEADER_X_FORWARDED_PROTO |
        Request::HEADER_X_FORWARDED_AWS_ELB;
}
