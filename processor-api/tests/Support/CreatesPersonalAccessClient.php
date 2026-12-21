<?php

declare(strict_types=1);

namespace Tests\Support;

use Laravel\Passport\ClientRepository;

/**
 * Passport cannot mint a personal access token without a personal access client to issue it.
 *
 * `RefreshDatabase` rebuilds the schema for every test, so the `oauth_clients` row that
 * `app:setup` creates once in a real environment is absent here. Without it `User::createToken()`
 * throws "Personal access client not found" and the endpoint answers 500.
 *
 * Only tests that exercise real token issuance need this. Tests that authenticate with
 * `Passport::actingAs()` bypass token creation entirely.
 */
trait CreatesPersonalAccessClient
{
    protected function createPersonalAccessClient(): void
    {
        app(ClientRepository::class)->createPersonalAccessGrantClient('Test Personal Access Client');
    }
}
