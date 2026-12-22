<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;

/**
 * Helpers for tests that put `oauth_clients` back into the shape Passport 12 wrote and then run the
 * migrations that moved it forward.
 */
trait PassportTwelveClients
{
    /**
     * Stores a client the way Passport 12 did, with the old columns filled in.
     *
     * @param array<string, mixed> $attributes
     */
    private function insertPassport12Client(array $attributes): void
    {
        DB::table('oauth_clients')->insert($attributes + [
            'user_id' => null,
            'name' => 'Stored by Passport 12',
            'secret' => null,
            'provider' => null,
            'redirect' => '',
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Calls an authenticated endpoint with the token, on a guard that has not seen an earlier token.
     */
    private function signedInRequest(string $token): TestResponse
    {
        $this->app->make('auth')->forgetGuards();
        Once::flush();

        return $this->withToken($token)->getJson('/api/v1/me');
    }
}
