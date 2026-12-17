<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\CreatesPersonalAccessClient;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * Connections made before the `assistant_connections` table existed are copied from the tokens
 * they left, and only assistants are: not personal access tokens, not other learners' tokens.
 */
final class AssistantConnectionsMigrationTest extends TestCase
{
    use ConnectsAnAssistant;
    use CreatesPersonalAccessClient;
    use RefreshDatabase;
    use SeedsBaselineData;

    public function test_existing_assistant_tokens_become_one_connection_each(): void
    {
        $this->seedBaselineData();
        $this->createPersonalAccessClient();
        $learner = User::factory()->create();
        $learner->createToken('personal', ['mcp:use']);

        $this->travelTo(now()->subDays(2)->startOfSecond());
        $assistant = $this->connectAssistant($learner);
        $connectedAt = now();
        $this->travelTo($connectedAt->copy()->addHours(4));
        $this->refresh($assistant['client_id'], $assistant['refresh_token'])->assertOk();

        $migration = require database_path('migrations/2026_12_17_000000_create_assistant_connections_table.php');
        $migration->down();
        $migration->up();

        $this->assertDatabaseCount('assistant_connections', 1);
        $row = DB::table('assistant_connections')->first();
        $this->assertSame($learner->id, $row->user_id);
        $this->assertSame((int) $assistant['client_id'], $row->client_id);
        $this->assertSame($connectedAt->toDateTimeString(), $row->connected_at);
        $this->assertSame($connectedAt->copy()->addHours(4)->toDateTimeString(), $row->last_renewed_at);
    }
}
