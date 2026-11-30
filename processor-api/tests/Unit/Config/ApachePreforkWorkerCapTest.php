<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PHPUnit\Framework\TestCase;

/**
 * Issue #760: with persistent database connections every Apache child holds one connection for
 * its lifetime, so MaxRequestWorkers is the most connections the API can hold open. The
 * production image sets it explicitly, because Apache's default (150) would let a burst exhaust
 * both the 512 MB of RAM and the Supabase session pooler.
 */
class ApachePreforkWorkerCapTest extends TestCase
{
    /**
     * Supabase's default session-pooler pool size on the Nano plan. It is not visible from the
     * repository: confirm it under Supabase, Database, Connection pooling before raising the cap.
     */
    private const POOLER_POOL_SIZE = 15;

    /**
     * Left for the health check's own connection, migrations run from CI, and Supabase's services.
     */
    private const CONNECTIONS_KEPT_FREE = 4;

    public function test_the_cap_stays_below_the_pooler_pool_with_room_to_spare(): void
    {
        $directives = $this->directives();

        $this->assertArrayHasKey('MaxRequestWorkers', $directives);
        $this->assertLessThanOrEqual(self::POOLER_POOL_SIZE - self::CONNECTIONS_KEPT_FREE, (int) $directives['MaxRequestWorkers']);
    }

    public function test_the_other_prefork_limits_agree_with_the_cap(): void
    {
        $directives = $this->directives();
        $cap = (int) $directives['MaxRequestWorkers'];

        $this->assertLessThanOrEqual($cap, (int) $directives['StartServers']);
        $this->assertLessThanOrEqual($cap, (int) $directives['MaxSpareServers'], 'Spare servers are idle children, each holding a connection.');
        $this->assertLessThanOrEqual((int) $directives['MaxSpareServers'], (int) $directives['MinSpareServers']);
        $this->assertLessThanOrEqual($cap, (int) ($directives['ServerLimit'] ?? $cap), 'ServerLimit never lets Apache grow past the cap.');
    }

    public function test_children_are_recycled_so_memory_growth_is_bounded(): void
    {
        $this->assertGreaterThan(0, (int) $this->directives()['MaxConnectionsPerChild']);
    }

    /**
     * @return array<string, string>
     */
    private function directives(): array
    {
        $path = dirname(__DIR__, 3).'/.docker/mpm-prefork-ci.conf';

        $this->assertFileExists($path);

        $directives = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
            if (preg_match('/^\s*([A-Za-z]+)\s+(\d+)\s*$/', $line, $match) === 1) {
                $directives[$match[1]] = $match[2];
            }
        }

        return $directives;
    }
}
