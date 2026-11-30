<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use PDO;
use Tests\TestCase;

/**
 * Issue #760: PHP opens a new Postgres connection on every request, and through the Supabase
 * pooler that costs about 250 ms. DB_PERSISTENT=true makes each Apache child keep its connection
 * (PDO::ATTR_PERSISTENT) between requests. It is off unless the environment turns it on, so
 * tests and local development keep one connection per process.
 */
class PgsqlPersistentConnectionConfigTest extends TestCase
{
    public function test_connections_are_not_persistent_by_default(): void
    {
        $options = config('database.connections.pgsql.options');

        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, $options);
    }

    public function test_the_flag_makes_the_connection_persistent(): void
    {
        $this->withEnv('DB_PERSISTENT', 'true');

        $options = $this->pgsqlOptions();

        $this->assertTrue($options[PDO::ATTR_PERSISTENT]);
    }

    public function test_the_flag_set_to_false_keeps_the_connection_non_persistent(): void
    {
        $this->withEnv('DB_PERSISTENT', 'false');

        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, $this->pgsqlOptions());
    }

    public function test_persistence_keeps_the_single_round_trip_option(): void
    {
        if (! defined('PDO::PGSQL_ATTR_DISABLE_PREPARES')) {
            $this->markTestSkipped('Needs pdo_pgsql.');
        }

        $this->withEnv('DB_PERSISTENT', 'true');

        $options = $this->pgsqlOptions();

        $this->assertTrue($options[PDO::ATTR_PERSISTENT]);
        $this->assertTrue($options[PDO::PGSQL_ATTR_DISABLE_PREPARES]);
    }

    public function test_the_health_check_never_reuses_a_persistent_connection(): void
    {
        // It exists to prove that a brand new connection is accepted.
        $this->withEnv('DB_PERSISTENT', 'true');

        $config = require base_path('config/database.php');

        $this->assertArrayNotHasKey(PDO::ATTR_PERSISTENT, $config['connections']['pgsql_health']['options']);
    }

    public function test_a_persistent_handle_is_reused_and_a_dropped_open_transaction_is_rolled_back(): void
    {
        if (config('database.default') !== 'pgsql' || ! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Needs the Postgres test lane (pdo_pgsql).');
        }

        // Stands in for a request that ends (an exception, a timeout, an exit) with its
        // transaction still open, followed by the next request served by the same Apache child.
        $first = $this->connect([PDO::ATTR_PERSISTENT => true]);
        $pid = (int) $first->query('select pg_backend_pid()')->fetchColumn();
        $first->beginTransaction();
        $first->query('select 1');

        $this->assertSame('idle in transaction', $this->backendState($pid));

        unset($first);
        gc_collect_cycles();

        $second = $this->connect([PDO::ATTR_PERSISTENT => true]);

        $this->assertSame($pid, (int) $second->query('select pg_backend_pid()')->fetchColumn(), 'The persistent backend is reused.');
        $this->assertFalse($second->inTransaction());
        $this->assertSame('idle', $this->backendState($pid), 'The leaked transaction is gone.');
    }

    /**
     * @return array<int, mixed>
     */
    private function pgsqlOptions(): array
    {
        $config = require base_path('config/database.php');

        return $config['connections']['pgsql']['options'];
    }

    private function withEnv(string $key, string $value): void
    {
        $previous = getenv($key);

        putenv("{$key}={$value}");
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;

        $this->beforeApplicationDestroyed(function () use ($key, $previous): void {
            $previous === false ? putenv($key) : putenv("{$key}={$previous}");
            unset($_ENV[$key], $_SERVER[$key]);
        });
    }

    private function backendState(int $pid): string
    {
        // A separate, non-persistent connection reads the state the server reports for the pid.
        $statement = $this->connect([])->prepare('select state from pg_stat_activity where pid = ?');
        $statement->execute([$pid]);

        return (string) $statement->fetchColumn();
    }

    /**
     * @param array<int, mixed> $options
     */
    private function connect(array $options): PDO
    {
        $config = config('database.connections.pgsql');

        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);

        return new PDO($dsn, $config['username'], $config['password'], $options + [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
