<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Passport;

use Laravel\Passport\Client;

/**
 * What makes a client an assistant: it registered itself as a public client that signs a learner in
 * with the authorization code grant. The website's own tokens and personal access tokens come from
 * other kinds of client, so they never count as one.
 */
final class AssistantClient
{
    public static function is(?Client $client): bool
    {
        return $client !== null && ! $client->confidential() && $client->hasGrantType('authorization_code');
    }
}
