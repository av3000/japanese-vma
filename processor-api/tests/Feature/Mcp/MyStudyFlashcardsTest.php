<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Enums\SavedListType;
use App\Domain\Shared\Enums\UserRole;
use App\Infrastructure\Persistence\Models\Catalogue;
use App\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\CreatesPersonalAccessClient;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * `get_flashcards` on the signed-in server takes the learner's own private lists, and gives away
 * nothing of anyone else's (AC-5). On the public server nothing changes, even for a caller who
 * sends a token (AC-7): that server never looks at one.
 */
final class MyStudyFlashcardsTest extends TestCase
{
    use ConnectsAnAssistant;
    use CreatesPersonalAccessClient;
    use RefreshDatabase;
    use SeedsBaselineData;

    private const SIGNED_IN_NOT_FOUND = 'No list with that id. Use find_decks or my_lists to get one.';

    private const PUBLIC_NOT_FOUND = 'No public list with that id. Use find_decks to get one.';

    private User $learner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->createPersonalAccessClient();
        $this->learner = User::factory()->create();
        $this->token = $this->connectAssistant($this->learner)['access_token'];
    }

    public function test_the_learner_gets_cards_from_their_own_private_list(): void
    {
        $private = $this->kanjiList($this->learner, private: true);

        $deck = $this->flashcards($this->token, $private->uuid)->assertOk()->json('result.structuredContent');

        $this->assertSame($private->uuid, $deck['deck']['uuid']);
        $this->assertCount(3, $deck['cards']);
    }

    public function test_another_learners_private_list_looks_like_a_list_that_does_not_exist(): void
    {
        $theirs = $this->kanjiList(User::factory()->create(), private: true);

        $private = $this->flashcards($this->token, $theirs->uuid)->assertOk()->json('result');
        $missing = $this->flashcards($this->token, (string) Str::uuid())->assertOk()->json('result');

        $this->assertTrue($private['isError']);
        $this->assertSame(self::SIGNED_IN_NOT_FOUND, $private['content'][0]['text']);
        $this->assertSame($missing, $private);
    }

    public function test_the_same_holds_when_the_caller_is_an_admin(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::ADMIN->value);
        $adminToken = $this->connectAssistant($admin)['access_token'];
        $theirs = $this->kanjiList($this->learner, private: true);

        $private = $this->flashcards($adminToken, $theirs->uuid)->assertOk()->json('result');
        $missing = $this->flashcards($adminToken, (string) Str::uuid())->assertOk()->json('result');

        $this->assertTrue($private['isError']);
        $this->assertSame($missing, $private);
    }

    public function test_another_learners_public_list_works(): void
    {
        $public = $this->kanjiList(User::factory()->create());

        $this->flashcards($this->token, $public->uuid)->assertOk()->assertJsonPath('result.structuredContent.deck.uuid', $public->uuid);
    }

    public function test_the_description_says_private_lists_work_and_the_public_one_is_unchanged(): void
    {
        $signedIn = $this->mcpCall('/mcp/my-study', $this->token, 'tools/list')->assertOk()->json('result.tools');
        $public = $this->mcpCall('/mcp/study', null, 'tools/list')->assertOk()->json('result.tools');

        $signedInFlashcards = collect($signedIn)->firstWhere('name', 'get_flashcards');
        $publicFlashcards = collect($public)->firstWhere('name', 'get_flashcards');

        $this->assertStringContainsString("The learner's own private lists work too.", $signedInFlashcards['description']);
        $this->assertStringStartsWith('Get a set of flashcards from a public study list, by the uuid find_decks gave', $publicFlashcards['description']);
        $this->assertSame($publicFlashcards['inputSchema'], $signedInFlashcards['inputSchema']);
        // The one difference: each card also names its item, so the learner's quiz can be saved.
        $signedInCard = $signedInFlashcards['outputSchema']['properties']['cards']['items'];
        $this->assertArrayHasKey('item', $signedInCard['properties']);
        $this->assertContains('item', $signedInCard['required']);
        unset($signedInCard['properties']['item']);
        $signedInCard['required'] = array_values(array_diff($signedInCard['required'], ['item']));
        $signedInSchema = $signedInFlashcards['outputSchema'];
        $signedInSchema['properties']['cards']['items'] = $signedInCard;
        $this->assertSame($publicFlashcards['outputSchema'], $signedInSchema);
    }

    // ------------------------------------------------------------------ AC-7

    public function test_the_public_server_answers_without_a_token_as_before(): void
    {
        $public = $this->kanjiList(User::factory()->create(), title: 'Public kanji');

        $tools = $this->mcpCall('/mcp/study', null, 'tools/list')->assertOk()->json('result.tools');
        $this->assertEqualsCanonicalizing(
            ['lookup_word', 'lookup_kanji', 'find_articles', 'read_article', 'find_decks', 'get_flashcards'],
            array_column($tools, 'name'),
        );

        $decks = $this->callTool(null, 'find_decks', ['kind' => 'kanji'], '/mcp/study')->assertOk()->json('result.structuredContent');
        $this->assertSame([$public->uuid], array_column($decks['results'], 'uuid'));

        $this->callTool(null, 'get_flashcards', ['deck' => $public->uuid], '/mcp/study')->assertOk()->assertJsonPath('result.structuredContent.deck.uuid', $public->uuid);
    }

    public function test_the_public_server_never_looks_at_a_token_so_a_private_list_stays_hidden_from_its_owner(): void
    {
        $private = $this->kanjiList($this->learner, private: true);
        $personal = $this->learner->createToken('personal', ['*'])->accessToken;

        foreach ([$this->token, $personal, 'not-a-token'] as $token) {
            $result = $this->callTool($token, 'get_flashcards', ['deck' => $private->uuid], '/mcp/study')->assertOk()->json('result');

            $this->assertTrue($result['isError']);
            $this->assertSame(self::PUBLIC_NOT_FOUND, $result['content'][0]['text']);
        }
    }

    public function test_the_public_server_has_no_sign_in_route_and_no_my_lists(): void
    {
        $result = $this->callTool(null, 'my_lists', ['kind' => 'kanji'], '/mcp/study')->json();

        $this->assertArrayHasKey('error', $result, 'an unknown tool is a protocol error on the public server');
    }

    private function flashcards(string $token, string $deck): \Illuminate\Testing\TestResponse
    {
        return $this->callTool($token, 'get_flashcards', ['deck' => $deck, 'count' => 3, 'seed' => 1]);
    }

    private function kanjiList(User $owner, bool $private = false, string $title = 'Kanji drill'): Catalogue
    {
        $factory = Catalogue::factory()->byUser($owner)->ofType(SavedListType::KANJIS);
        $list = ($private ? $factory->asPrivate() : $factory)->create(['title' => $title]);

        foreach (['一', '二', '三'] as $kanji) {
            $itemId = (int) DB::table('japanese_kanji_bank_long')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'kanji' => $kanji,
                'onyomi' => 'ジ|',
                'kunyomi' => 'あざ|',
                'meaning' => "meaning of {$kanji}|",
                'nanori' => '-',
                'grade' => '1',
                'stroke_count' => 8,
                'jlpt' => '5',
                'frequency' => '100',
                'radicals' => '-',
                'radical_parts' => '-',
            ]);

            DB::table('customlist_object')->insert([
                'list_id' => $list->id,
                'listtype_id' => SavedListType::KANJIS->value,
                'real_object_id' => $itemId,
            ]);
        }

        return $list;
    }
}
