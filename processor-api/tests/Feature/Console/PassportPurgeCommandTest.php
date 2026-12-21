<?php

declare(strict_types=1);

namespace Tests\Feature\Console;

use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * `passport:purge` deletes the revoked and expired OAuth rows that every renewal of a connected
 * assistant leaves behind. The rows are written directly so each test controls the exact expiry
 * times; the ids are plain integers because these tables have no foreign keys.
 */
final class PassportPurgeCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_purge_exits_zero_on_a_migrated_database(): void
    {
        $this->artisan('passport:purge')->assertExitCode(0);
    }

    public function test_purge_deletes_revoked_and_long_expired_rows_and_keeps_live_ones(): void
    {
        $now = now();

        $this->insertTokenPair('revoked', revoked: true, accessExpiresAt: $now->copy()->addHour(), refreshExpiresAt: $now->copy()->addDays(30));
        $this->insertTokenPair('dead', revoked: false, accessExpiresAt: $now->copy()->subDays(8), refreshExpiresAt: $now->copy()->subDays(8));
        // The normal state of an active assistant: its one-hour access token has run out, its
        // 30-day refresh token has not, so the pair is still the way back in.
        $this->insertTokenPair('active', revoked: false, accessExpiresAt: $now->copy()->subHour(), refreshExpiresAt: $now->copy()->addDays(30));

        $this->insertAuthCode('revoked', revoked: true, expiresAt: $now->copy()->addMinutes(10));
        $this->insertAuthCode('dead', revoked: false, expiresAt: $now->copy()->subDays(8));
        // Expired, but inside the default 168 hours of retention.
        $this->insertAuthCode('fresh', revoked: false, expiresAt: $now->copy()->subDay());
        $this->insertAuthCode('live', revoked: false, expiresAt: $now->copy()->addMinutes(10));

        $this->artisan('passport:purge')->assertExitCode(0);

        $this->assertSame(['active'], $this->ids('oauth_access_tokens'));
        $this->assertSame(['active-r'], $this->ids('oauth_refresh_tokens'));
        $this->assertSame(['fresh', 'live'], $this->ids('oauth_auth_codes'));
    }

    public function test_purge_keeps_a_revoked_access_token_while_its_refresh_token_is_live(): void
    {
        $now = now();

        // Passport 13 keeps any access token that still has a usable refresh token. The app never
        // produces this pair (a renewal and a disconnect revoke both), so this pins the vendor rule.
        $this->insertTokenPair('odd', revoked: true, accessExpiresAt: $now->copy()->addHour(), refreshExpiresAt: $now->copy()->addDays(30), refreshRevoked: false);

        $this->artisan('passport:purge')->assertExitCode(0);
        $this->assertSame(['odd'], $this->ids('oauth_access_tokens'));

        DB::table('oauth_refresh_tokens')->update(['revoked' => true]);

        $this->artisan('passport:purge')->assertExitCode(0);
        $this->assertSame([], $this->ids('oauth_access_tokens'));
    }

    public function test_purge_is_scheduled_daily_without_overlapping(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (ScheduledEvent $event): bool => str_contains($event->command ?? '', 'passport:purge'));

        $this->assertNotNull($event, 'passport:purge is not registered in the scheduler.');
        $this->assertSame('30 3 * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping, 'The purge should not overlap itself.');
    }

    private function insertTokenPair(string $id, bool $revoked, Carbon $accessExpiresAt, Carbon $refreshExpiresAt, ?bool $refreshRevoked = null): void
    {
        DB::table('oauth_access_tokens')->insert([
            'id' => $id,
            'user_id' => null,
            'client_id' => 1,
            'scopes' => '["mcp:use"]',
            'revoked' => $revoked,
            'created_at' => now(),
            'updated_at' => now(),
            'expires_at' => $accessExpiresAt,
        ]);

        DB::table('oauth_refresh_tokens')->insert([
            'id' => $id.'-r',
            'access_token_id' => $id,
            'revoked' => $refreshRevoked ?? $revoked,
            'expires_at' => $refreshExpiresAt,
        ]);
    }

    private function insertAuthCode(string $id, bool $revoked, Carbon $expiresAt): void
    {
        DB::table('oauth_auth_codes')->insert([
            'id' => $id,
            'user_id' => 1,
            'client_id' => 1,
            'scopes' => '["mcp:use"]',
            'revoked' => $revoked,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * @return list<string>
     */
    private function ids(string $table): array
    {
        return DB::table($table)->orderBy('id')->pluck('id')->all();
    }
}
