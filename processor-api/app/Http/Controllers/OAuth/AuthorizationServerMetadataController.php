<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use Illuminate\Http\JsonResponse;

/**
 * Tells an assistant where to sign a learner in (RFC 8414).
 *
 * The package builds these addresses from the request's own host. Behind the website's nginx that
 * is the backend's host, but the learner's session cookie belongs to the website's host
 * (ADR 0004), so every address here is built from the configured website address instead,
 * whichever host answered.
 */
final class AuthorizationServerMetadataController
{
    public function __invoke(): JsonResponse
    {
        $website = rtrim((string) config('mcp.authorization_server'), '/');

        return response()->json([
            'issuer' => $website,
            'authorization_endpoint' => $website.'/oauth/authorize',
            'token_endpoint' => $website.'/oauth/token',
            'registration_endpoint' => $website.'/oauth/register',
            'response_types_supported' => ['code'],
            'code_challenge_methods_supported' => ['S256'],
            'scopes_supported' => ['mcp:use'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none'],
        ]);
    }
}
