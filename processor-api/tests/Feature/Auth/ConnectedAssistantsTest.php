<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Infrastructure\Persistence\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\CreatesPersonalAccessClient;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * The learner's list of connected assistants and the way to cut one off (#814).
 *
 * The learner is signed in with a personal access token here, because that is a credential the
 * `api` guard accepts; the page itself uses the website session, which the same guard accepts too.
 */
final class ConnectedAssistantsTest extends TestCase
{
    use ConnectsAnAssistant;
    use CreatesPersonalAccessClient;
    use RefreshDatabase;
    use SeedsBaselineData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->createPersonalAccessClient();
        config(['app.frontend_url' => 'https://site.example']);
    }

    public function test_it_lists_one_row_per_assistant_however_many_times_it_renewed(): void
    {
        $learner = User::factory()->create();
        $this->travelTo(now()->subDays(10)->startOfSecond());
        $assistant = $this->connectAssistant($learner);
        $connectedAt = now();

        $this->travelTo($connectedAt->copy()->addHours(2));
        $second = $this->refresh($assistant['client_id'], $assistant['refresh_token'])->assertOk()->json();
        $this->travelTo($connectedAt->copy()->addHours(5));
        $third = $this->refresh($assistant['client_id'], $second['refresh_token'])->assertOk()->json();
        $this->assertNotSame($assistant['access_token'], $third['access_token']);

        $rows = $this->asLearner($learner)->getJson('/api/v1/me/assistants')->assertOk()->json('data');

        $this->assertCount(1, $rows);
        $this->assertSame('Test assistant', $rows[0]['name']);
        $this->assertSame('http://localhost:33418/callback', $rows[0]['redirect_uri']);
        $this->assertSame($connectedAt->toIso8601String(), $rows[0]['connected_at']);
        $this->assertSame($connectedAt->copy()->addHours(5)->toIso8601String(), $rows[0]['last_renewed_at']);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $rows[0]['uuid']);
        $this->assertArrayNotHasKey('id', $rows[0]);
        $this->assertArrayNotHasKey('client_id', $rows[0]);
    }

    public function test_the_dates_survive_pruning_of_the_old_tokens(): void
    {
        $learner = User::factory()->create();
        $this->travelTo(now()->subDays(3)->startOfSecond());
        $assistant = $this->connectAssistant($learner);
        $connectedAt = now();

        $this->travelTo($connectedAt->copy()->addHours(3));
        $this->refresh($assistant['client_id'], $assistant['refresh_token'])->assertOk();

        // What `passport:purge` deletes: revoked tokens and revoked refresh tokens. The command itself
        // also clears the device code table, which this app has no migration for.
        $this->assertGreaterThan(0, DB::table('oauth_access_tokens')->where('revoked', true)->count());
        DB::table('oauth_refresh_tokens')->where('revoked', true)->delete();
        DB::table('oauth_access_tokens')->where('revoked', true)->delete();
        $this->assertSame(0, DB::table('oauth_access_tokens')->where('revoked', true)->count());

        $row = $this->asLearner($learner)->getJson('/api/v1/me/assistants')->assertOk()->json('data.0');

        $this->assertSame($connectedAt->toIso8601String(), $row['connected_at']);
        $this->assertSame($connectedAt->copy()->addHours(3)->toIso8601String(), $row['last_renewed_at']);
    }

    public function test_an_assistant_whose_refresh_token_has_expired_is_no_longer_listed_and_a_new_connection_starts_over(): void
    {
        $learner = User::factory()->create();
        $this->travelTo(now()->subDays(40)->startOfSecond());
        $assistant = $this->connectAssistant($learner);
        $clientId = $assistant['client_id'];
        $this->travelBack();

        // The token library reads the real clock, so the thirty days are written into the rows.
        DB::table('oauth_access_tokens')->update(['expires_at' => now()->subDays(39)]);
        DB::table('oauth_refresh_tokens')->update(['expires_at' => now()->subDays(10)]);

        $this->assertSame([], $this->asLearner($learner)->getJson('/api/v1/me/assistants')->assertOk()->json('data'));

        $reconnected = $this->authorizeAssistant($learner, $clientId);
        $this->callTool($reconnected['access_token'], 'my_lists', ['kind' => 'kanji'])->assertOk();

        $row = $this->asLearner($learner)->getJson('/api/v1/me/assistants')->assertOk()->json('data.0');
        $this->assertTrue(Carbon::parse($row['connected_at'])->greaterThan(now()->subMinute()), 'a connection that lapsed starts over');
    }

    public function test_removing_cuts_off_the_access_token_the_refresh_token_and_a_code_not_yet_exchanged(): void
    {
        $learner = User::factory()->create();
        $assistant = $this->connectAssistant($learner);
        $clientId = $assistant['client_id'];
        $this->callTool($assistant['access_token'], 'my_lists', ['kind' => 'kanji'])->assertOk();

        // A learner who is connected is not asked again, so the code comes straight back; the
        // assistant has not exchanged it when the learner removes the connection.
        $verifier = 'v'.str_repeat('x', 63);
        $approved = $this->openAllowPage($learner, $clientId, $verifier);
        $approved->assertRedirect();
        parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $returned);
        $unexchangedCode = $returned['code'];

        $uuid = $this->asLearner($learner)->getJson('/api/v1/me/assistants')->json('data.0.uuid');
        $this->asLearner($learner)->deleteJson('/api/v1/me/assistants/'.$uuid)->assertNoContent();

        $this->callTool($assistant['access_token'], 'my_lists', ['kind' => 'kanji'])->assertUnauthorized();
        $this->refresh($clientId, $assistant['refresh_token'])->assertBadRequest();
        $this->exchange($clientId, $unexchangedCode, $verifier)->assertBadRequest();

        $this->assertSame([], $this->asLearner($learner)->getJson('/api/v1/me/assistants')->json('data'));
        $this->assertDatabaseHas('oauth_clients', ['id' => $clientId]);
    }

    public function test_connecting_the_same_assistant_again_after_removal_shows_the_allow_page(): void
    {
        $learner = User::factory()->create();
        $assistant = $this->connectAssistant($learner);
        $clientId = $assistant['client_id'];

        $uuid = $this->asLearner($learner)->getJson('/api/v1/me/assistants')->json('data.0.uuid');
        $this->asLearner($learner)->deleteJson('/api/v1/me/assistants/'.$uuid)->assertNoContent();

        $page = $this->openAllowPage($learner, $clientId, 'v'.str_repeat('y', 63));

        $page->assertOk();
        $page->assertSee('>Allow</button>', false);

        $again = $this->authorizeAssistant($learner, $clientId);
        $this->callTool($again['access_token'], 'my_lists', ['kind' => 'kanji'])->assertOk();

        $newRow = $this->asLearner($learner)->getJson('/api/v1/me/assistants')->json('data.0');
        $this->assertNotSame($uuid, $newRow['uuid']);
    }

    public function test_removing_it_for_one_learner_leaves_another_learners_access_alone(): void
    {
        $first = User::factory()->create();
        $second = User::factory()->create();
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');
        $firstTokens = $this->authorizeAssistant($first, $clientId);
        $secondTokens = $this->authorizeAssistant($second, $clientId);

        $uuid = $this->asLearner($first)->getJson('/api/v1/me/assistants')->json('data.0.uuid');
        $this->asLearner($first)->deleteJson('/api/v1/me/assistants/'.$uuid)->assertNoContent();

        $this->callTool($firstTokens['access_token'], 'my_lists', ['kind' => 'kanji'])->assertUnauthorized();
        $this->callTool($secondTokens['access_token'], 'my_lists', ['kind' => 'kanji'])->assertOk();
        $this->refresh($clientId, $secondTokens['refresh_token'])->assertOk();
        $this->assertCount(1, $this->asLearner($second)->getJson('/api/v1/me/assistants')->json('data'));
    }

    public function test_another_learners_connection_answers_404_and_nothing_changes(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $assistant = $this->connectAssistant($owner);

        $uuid = $this->asLearner($owner)->getJson('/api/v1/me/assistants')->json('data.0.uuid');

        $this->asLearner($other)->deleteJson('/api/v1/me/assistants/'.$uuid)->assertNotFound();
        $this->asLearner($other)->deleteJson('/api/v1/me/assistants/00000000-0000-4000-8000-000000000000')->assertNotFound();
        $this->asLearner($other)->deleteJson('/api/v1/me/assistants/not-a-uuid')->assertNotFound();

        $this->callTool($assistant['access_token'], 'my_lists', ['kind' => 'kanji'])->assertOk();
        $this->assertCount(1, $this->asLearner($owner)->getJson('/api/v1/me/assistants')->json('data'));
        $this->assertSame([], $this->asLearner($other)->getJson('/api/v1/me/assistants')->json('data'));
    }

    public function test_the_list_only_holds_assistants_not_personal_access_tokens_or_the_websites_own_tokens(): void
    {
        $learner = User::factory()->create();
        $learner->createToken('personal', ['*']);
        $learner->createToken('personal with the assistant scope', ['mcp:use']);

        $this->assertSame([], $this->asLearner($learner)->getJson('/api/v1/me/assistants')->assertOk()->json('data'));
        $this->assertDatabaseCount('assistant_connections', 0);
    }

    public function test_an_assistants_own_token_cannot_call_the_endpoints(): void
    {
        $learner = User::factory()->create();
        $assistant = $this->connectAssistant($learner);

        $this->forgetThePreviousRequest();
        $this->withToken($assistant['access_token'])->getJson('/api/v1/me/assistants')->assertUnauthorized();

        $this->forgetThePreviousRequest();
        $uuid = $this->asLearner($learner)->getJson('/api/v1/me/assistants')->json('data.0.uuid');
        $this->forgetThePreviousRequest();
        $this->withToken($assistant['access_token'])->deleteJson('/api/v1/me/assistants/'.$uuid)->assertUnauthorized();
    }

    public function test_a_signed_out_caller_is_refused(): void
    {
        $this->getJson('/api/v1/me/assistants')->assertUnauthorized();
        $this->deleteJson('/api/v1/me/assistants/00000000-0000-4000-8000-000000000000')->assertUnauthorized();
    }

    public function test_the_name_the_assistant_chose_comes_back_unchanged_as_text(): void
    {
        $learner = User::factory()->create();
        $hostile = '<img src=x onerror=alert(1)> Claude';
        $clientId = (string) $this->registerAssistant(name: $hostile)->assertCreated()->json('client_id');
        $this->authorizeAssistant($learner, $clientId);

        $row = $this->asLearner($learner)->getJson('/api/v1/me/assistants')->json('data.0');

        $this->assertSame($hostile, $row['name']);
    }

    public function test_the_list_gives_the_address_to_connect_an_assistant_to_and_none_where_the_server_is_off(): void
    {
        $learner = User::factory()->create();
        config(['app.url' => 'https://api.example/', 'study_mcp.enabled' => true]);

        $this->asLearner($learner)->getJson('/api/v1/me/assistants')
            ->assertOk()
            ->assertJsonPath('data', [])
            ->assertJsonPath('connect_url', 'https://api.example/mcp/my-study');

        config(['study_mcp.enabled' => false]);

        $this->asLearner($learner)->getJson('/api/v1/me/assistants')
            ->assertOk()
            ->assertJsonPath('connect_url', null);
    }

    public function test_a_failing_bookkeeping_write_is_reported_but_the_assistant_still_connects(): void
    {
        Exceptions::fake();
        Schema::drop('assistant_connections');

        $learner = User::factory()->create();
        $assistant = $this->connectAssistant($learner);

        $this->assertNotSame('', $assistant['access_token']);
        $this->assertNotSame('', $assistant['refresh_token']);
        Exceptions::assertReported(QueryException::class);
    }

    /**
     * A request signed in as the learner, with guards that carry nobody over from the previous request.
     */
    private function asLearner(User $learner): self
    {
        $this->forgetThePreviousRequest();

        return $this->withToken($learner->createToken('web', ['*'])->accessToken);
    }
}
