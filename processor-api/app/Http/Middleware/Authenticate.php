<?php

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\Authenticate as Middleware;

class Authenticate extends Middleware
{
    /**
     * Get the path the user should be redirected to when they are not authenticated.
     *
     * @param \Illuminate\Http\Request $request
     *
     * @return string|null
     */
    protected function redirectTo($request)
    {
        // The OAuth pages are sent to the website's login by the exception handler, and the MCP server
        // answers 401: neither has a login route of its own on this host.
        if ($request->is('api/*', 'mcp/*', 'oauth/*') || $request->expectsJson()) {
            return null;
        }

        // For web routes, redirect to login
        return route('login');
    }
}
