<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use Illuminate\Support\Facades\DB;
use PDO;
use Tests\TestCase;

/**
 * Issue #758: with pdo_pgsql's default, every query is a prepare round trip followed by an
 * execute round trip. PGSQL_ATTR_DISABLE_PREPARES sends the text and the parameters in one
 * message (PQexecParams) while the server still binds the parameters.
 */
class PgsqlDisablePreparesConfigTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'pgsql' || ! extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Needs the Postgres test lane (pdo_pgsql).');
        }
    }

    public function test_pgsql_connection_disables_prepares_and_keeps_emulation_off(): void
    {
        $options = config('database.connections.pgsql.options');

        $this->assertTrue($options[PDO::PGSQL_ATTR_DISABLE_PREPARES]);

        $pdo = DB::connection('pgsql')->getPdo();

        $this->assertTrue($pdo->getAttribute(PDO::PGSQL_ATTR_DISABLE_PREPARES));
        $this->assertFalse($pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES));
    }

    public function test_a_statement_is_not_prepared_on_the_server(): void
    {
        $pdo = DB::connection('pgsql')->getPdo();

        // The statement stays alive, so a server-side prepare would still be listed.
        $statement = $pdo->prepare('select ?::int as value');
        $statement->execute([1]);

        $this->assertSame(0, $this->preparedStatementCount($pdo));
        $this->assertSame(1, (int) $statement->fetchColumn());
    }

    public function test_default_pdo_pgsql_does_prepare_on_the_server(): void
    {
        // Control: without the option the same statement shows up, so the test above can fail.
        $pdo = $this->connectWithOptions([]);

        $statement = $pdo->prepare('select ?::int as value');
        $statement->execute([1]);

        $this->assertSame(1, $this->preparedStatementCount($pdo));
    }

    public function test_server_side_binding_still_handles_booleans_json_arrays_and_nulls(): void
    {
        $connection = DB::connection('pgsql');

        $row = $connection->selectOne(
            'select ?::boolean as flag, ?::jsonb as doc, (?::int = any(?::int[])) as hit, ?::text as nothing',
            [false, json_encode(['a' => [1, 2]]), 2, '{1,2,3}', null],
        );

        $this->assertFalse($row->flag);
        $this->assertSame(['a' => [1, 2]], json_decode($row->doc, true));
        $this->assertTrue($row->hit);
        $this->assertNull($row->nothing);
    }

    public function test_the_flag_turns_the_option_off(): void
    {
        $this->withEnv('DB_DISABLE_PREPARES', 'false');

        $config = require base_path('config/database.php');

        $this->assertArrayNotHasKey(PDO::PGSQL_ATTR_DISABLE_PREPARES, $config['connections']['pgsql']['options']);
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

    private function preparedStatementCount(PDO $pdo): int
    {
        // The counting query is itself prepared on a default connection, so leave it out.
        return (int) $pdo->query(
            "select count(*) from pg_prepared_statements where statement not like '%pg_prepared_statements%'",
        )->fetchColumn();
    }

    /**
     * @param array<int, mixed> $options
     */
    private function connectWithOptions(array $options): PDO
    {
        $config = config('database.connections.pgsql');

        $dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $config['host'], $config['port'], $config['database']);

        return new PDO($dsn, $config['username'], $config['password'], $options + [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
