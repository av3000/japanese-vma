<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Enums\SavedListType;
use App\Infrastructure\Persistence\Models\Catalogue;
use App\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * AC-1: the whole sign-in, as an assistant would run it, ending in `my_lists` showing a private list.
 *
 * The check with a real assistant and a browser is the maintainer's; this test is its stand-in over
 * HTTP: register, open the "Allow" page with PKCE, click "Allow", exchange the code, call a tool,
 * renew the token.
 */
final class MyStudyServerFlowTest extends TestCase
{
    use ConnectsAnAssistant;
    use RefreshDatabase;
    use SeedsBaselineData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
    }

    public function test_a_learner_signs_in_allows_the_assistant_and_my_lists_returns_a_private_list(): void
    {
        $learner = User::factory()->create();
        $private = Catalogue::factory()->byUser($learner)->ofType(SavedListType::KANJIS)->asPrivate()->create(['title' => 'My secret kanji']);

        $session = $this->connectAssistant($learner);

        $lists = $this->callTool($session['access_token'], 'my_lists', ['kind' => 'kanji'])
            ->assertOk()
            ->json('result.structuredContent');

        $this->assertSame([$private->uuid], array_column($lists['results'], 'uuid'));
        $this->assertSame('My secret kanji', $lists['results'][0]['title']);
        $this->assertSame(1, $lists['total']);
        $this->assertFalse($lists['has_more']);
    }

    public function test_the_access_token_lasts_an_hour(): void
    {
        $session = $this->connectAssistant(User::factory()->create());

        $this->assertEqualsWithDelta(3600, $session['expires_in'], 5);
    }

    public function test_a_refresh_token_is_replaced_on_each_use_and_the_old_one_stops_working(): void
    {
        $learner = User::factory()->create();
        $first = $this->connectAssistant($learner);

        $second = $this->refresh($first['client_id'], $first['refresh_token'])->assertOk()->json();

        $this->assertNotSame($first['refresh_token'], $second['refresh_token']);
        $this->callTool($second['access_token'], 'my_lists', ['kind' => 'kanji'])->assertOk();

        $this->refresh($first['client_id'], $first['refresh_token'])->assertStatus(400);
        $this->refresh($first['client_id'], $second['refresh_token'])->assertOk();
    }

    public function test_a_refresh_token_lasts_thirty_days(): void
    {
        $session = $this->connectAssistant(User::factory()->create());

        $row = \DB::table('oauth_refresh_tokens')->first();
        $expires = \Carbon\CarbonImmutable::parse($row->expires_at);

        $this->assertEqualsWithDelta(30, now()->diffInDays($expires, true), 1);
        $this->assertNotEmpty($session['refresh_token']);
    }

    public function test_the_signed_in_server_lists_the_six_public_tools_my_lists_the_two_list_changes_and_the_quiz_save(): void
    {
        $session = $this->connectAssistant(User::factory()->create());

        $tools = $this->mcpCall('/mcp/my-study', $session['access_token'], 'tools/list')->assertOk()->json('result.tools');

        $this->assertEqualsCanonicalizing(
            ['lookup_word', 'lookup_kanji', 'find_articles', 'read_article', 'find_decks', 'get_flashcards', 'my_lists', 'add_to_list', 'remove_from_list', 'record_study_session'],
            array_column($tools, 'name'),
        );
    }
}
