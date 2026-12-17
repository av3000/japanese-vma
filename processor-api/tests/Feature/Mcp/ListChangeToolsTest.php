<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Application\Catalogues\Interfaces\Repositories\CatalogueItemRepositoryInterface;
use App\Domain\Shared\Enums\SavedListType;
use App\Domain\Shared\Enums\UserRole;
use App\Infrastructure\Persistence\Models\Catalogue;
use App\Infrastructure\Persistence\Models\User;
use App\Infrastructure\Persistence\Repositories\CatalogueItemRepository;
use App\Mcp\Tools\AddToListTool;
use App\Mcp\Tools\RemoveFromListTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * `add_to_list` and `remove_from_list` over the real sign-in: a learner's assistant changes the
 * learner's own lists and nobody else's.
 */
final class ListChangeToolsTest extends TestCase
{
    use ConnectsAnAssistant;
    use RefreshDatabase;
    use SeedsBaselineData;

    private const NOT_YOUR_LIST = 'No list of yours with that id. Use my_lists to get one.';

    /** Large on purpose: a small number would turn up in any text by chance. */
    private const ITEM_ID = 987654;

    private User $learner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->learner = User::factory()->create();
        $this->token = $this->connectAssistant($this->learner)['access_token'];
    }

    public function test_the_tools_say_they_change_data_and_what_kind_of_change(): void
    {
        $add = app(AddToListTool::class)->toArray();
        $remove = app(RemoveFromListTool::class)->toArray();

        $this->assertSame('add_to_list', $add['name']);
        $this->assertSame('remove_from_list', $remove['name']);

        foreach ([$add, $remove] as $tool) {
            $this->assertFalse($tool['annotations']['readOnlyHint'] ?? false);
            $this->assertTrue($tool['annotations']['idempotentHint']);
            $this->assertFalse($tool['annotations']['openWorldHint']);
            $this->assertSame(['list', 'item'], array_keys($tool['inputSchema']['properties']));
            $this->assertSame(['list', 'item'], $tool['inputSchema']['required']);
            $this->assertSame(['status', 'list', 'item', 'message'], array_keys($tool['outputSchema']['properties']));
        }

        $this->assertFalse($add['annotations']['destructiveHint']);
        $this->assertTrue($remove['annotations']['destructiveHint']);
    }

    public function test_adding_an_item_puts_it_on_the_list_and_adding_it_again_changes_nothing(): void
    {
        $list = $this->list($this->learner, SavedListType::WORDS);
        $word = $this->word('猫');

        $first = $this->add($this->token, $list->uuid, $word['uuid'])->assertOk()->json('result.structuredContent');
        $again = $this->add($this->token, $list->uuid, $word['uuid'])->assertOk()->json('result');

        $this->assertSame('added', $first['status']);
        $this->assertSame(['uuid' => $list->uuid, 'title' => $list->title], $first['list']);
        $this->assertSame(['uuid' => $word['uuid'], 'label' => '猫', 'kind' => 'words'], $first['item']);
        $this->assertSame("Added 猫 to {$list->title}.", $first['message']);

        $this->assertFalse($again['isError'] ?? false);
        $this->assertSame('already_on_list', $again['structuredContent']['status']);
        $this->assertSame(1, $this->entries($list, $word['id']));
    }

    public function test_removing_an_item_takes_it_off_and_removing_it_again_changes_nothing(): void
    {
        $list = $this->list($this->learner, SavedListType::KANJIS);
        $kanji = $this->kanji('猫');
        $this->putOnList($list, SavedListType::KANJIS, $kanji['id']);

        $first = $this->remove($this->token, $list->uuid, $kanji['uuid'])->assertOk()->json('result.structuredContent');
        $again = $this->remove($this->token, $list->uuid, $kanji['uuid'])->assertOk()->json('result');

        $this->assertSame('removed', $first['status']);
        $this->assertSame("Removed 猫 from {$list->title}.", $first['message']);
        $this->assertFalse($again['isError'] ?? false);
        $this->assertSame('not_on_list', $again['structuredContent']['status']);
        $this->assertSame(0, $this->entries($list, $kanji['id']));
    }

    public function test_a_radical_can_be_added_to_a_radicals_list(): void
    {
        $list = $this->list($this->learner, SavedListType::RADICALS);
        $radical = $this->radical('氵');

        $result = $this->add($this->token, $list->uuid, $radical['uuid'])->assertOk()->json('result.structuredContent');

        $this->assertSame('added', $result['status']);
        $this->assertSame('radicals', $result['item']['kind']);
        $this->assertSame(1, $this->entries($list, $radical['id']));
    }

    public function test_a_known_list_takes_the_kind_of_item_it_holds(): void
    {
        $list = $this->list($this->learner, SavedListType::KNOWNKANJIS);
        $kanji = $this->kanji('猫');

        $result = $this->add($this->token, $list->uuid, $kanji['uuid'])->assertOk()->json('result.structuredContent');

        $this->assertSame('added', $result['status']);
    }

    public function test_another_learners_list_answers_like_a_list_that_does_not_exist_whoever_asks(): void
    {
        $other = User::factory()->create();
        $theirsPrivate = $this->list($other, SavedListType::WORDS, private: true);
        $theirsPublic = $this->list($other, SavedListType::WORDS);
        $word = $this->word('猫');
        $this->putOnList($theirsPublic, SavedListType::WORDS, $word['id']);

        $admin = User::factory()->create();
        $admin->assignRole(UserRole::ADMIN->value);
        $adminToken = $this->connectAssistant($admin)['access_token'];

        foreach ([$this->token, $adminToken] as $token) {
            $missing = $this->add($token, (string) Str::uuid(), $word['uuid'])->assertOk()->json('result');
            $this->assertTrue($missing['isError']);
            $this->assertSame(self::NOT_YOUR_LIST, $missing['content'][0]['text']);

            foreach ([$theirsPrivate, $theirsPublic] as $list) {
                $this->assertSame($missing, $this->add($token, $list->uuid, $word['uuid'])->json('result'));
                $this->assertSame($missing, $this->remove($token, $list->uuid, $word['uuid'])->json('result'));
            }
        }

        $this->assertSame(0, $this->entries($theirsPrivate, $word['id']));
        $this->assertSame(1, $this->entries($theirsPublic, $word['id']), 'a stranger could not take it off');
    }

    public function test_someone_elses_public_list_answers_the_same_even_with_an_item_of_the_wrong_kind_or_a_sentence_list(): void
    {
        $other = User::factory()->create();
        $publicKanji = $this->list($other, SavedListType::KANJIS);
        $publicSentences = $this->list($other, SavedListType::SENTENCES);
        $word = $this->word('猫');

        $admin = User::factory()->create();
        $admin->assignRole(UserRole::ADMIN->value);
        $adminToken = $this->connectAssistant($admin)['access_token'];

        foreach ([$this->token, $adminToken] as $token) {
            $missing = $this->add($token, (string) Str::uuid(), $word['uuid'])->assertOk()->json('result');

            foreach ([$publicKanji, $publicSentences] as $list) {
                $this->assertSame($missing, $this->add($token, $list->uuid, $word['uuid'])->json('result'));
                $this->assertSame($missing, $this->remove($token, $list->uuid, $word['uuid'])->json('result'));
            }
        }

        $this->assertSame(0, DB::table('customlist_object')->count());
    }

    public function test_an_item_of_the_wrong_kind_is_refused_and_names_both_kinds(): void
    {
        $kanjiList = $this->list($this->learner, SavedListType::KANJIS);
        $word = $this->word('猫');

        $result = $this->add($this->token, $kanjiList->uuid, $word['uuid'])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('holds kanji', $result['content'][0]['text']);
        $this->assertStringContainsString('of kind words', $result['content'][0]['text']);
        $this->assertSame(0, DB::table('customlist_object')->where('list_id', $kanjiList->id)->count());
    }

    public function test_an_item_whose_number_matches_one_of_another_kind_is_still_refused(): void
    {
        // The kanji and the word share a number; only the kind tells them apart.
        $kanjiList = $this->list($this->learner, SavedListType::KANJIS);
        $word = $this->word('猫', id: 4242);
        $this->kanji('犬', id: 4242);

        $result = $this->add($this->token, $kanjiList->uuid, $word['uuid'])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertSame(0, DB::table('customlist_object')->where('list_id', $kanjiList->id)->count());
    }

    public function test_an_item_uuid_that_is_no_kanji_word_or_radical_is_an_error(): void
    {
        $list = $this->list($this->learner, SavedListType::WORDS);

        $result = $this->add($this->token, $list->uuid, (string) Str::uuid())->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('No kanji, word or radical with that item id', $result['content'][0]['text']);
    }

    public function test_a_list_of_sentences_cannot_be_changed(): void
    {
        $list = $this->list($this->learner, SavedListType::SENTENCES);
        $word = $this->word('猫');

        $result = $this->add($this->token, $list->uuid, $word['uuid'])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertSame('Only lists of kanji, words or radicals can be changed here.', $result['content'][0]['text']);
    }

    public function test_invalid_arguments_are_an_error_naming_the_field(): void
    {
        foreach ([[], ['list' => 'x', 'item' => 'y'], ['list' => (string) Str::uuid()], ['item' => (string) Str::uuid()]] as $arguments) {
            foreach (['add_to_list', 'remove_from_list'] as $tool) {
                $result = $this->callTool($this->token, $tool, $arguments)->assertOk()->json('result');

                $this->assertTrue($result['isError']);
                $this->assertMatchesRegularExpression('/^(list|item):/m', $result['content'][0]['text']);
            }
        }
    }

    public function test_no_answer_carries_an_integer_id(): void
    {
        $list = $this->list($this->learner, SavedListType::WORDS, id: 765432);
        $other = $this->list(User::factory()->create(), SavedListType::WORDS, private: true, id: 765433);
        $kanjiList = $this->list($this->learner, SavedListType::KANJIS, id: 765434);
        $word = $this->word('猫', id: self::ITEM_ID);

        $bodies = [
            $this->add($this->token, $list->uuid, $word['uuid']),
            $this->add($this->token, $list->uuid, $word['uuid']),
            $this->remove($this->token, $list->uuid, $word['uuid']),
            $this->remove($this->token, $list->uuid, $word['uuid']),
            $this->add($this->token, $other->uuid, $word['uuid']),
            $this->add($this->token, $kanjiList->uuid, $word['uuid']),
            $this->remove($this->token, $kanjiList->uuid, $word['uuid']),
        ];

        foreach ($bodies as $response) {
            $json = $response->assertOk()->getContent();

            foreach ([self::ITEM_ID, 765432, 765433, 765434] as $id) {
                $this->assertStringNotContainsString((string) $id, $json);
            }
        }
    }

    public function test_a_second_add_that_read_the_list_before_the_first_one_wrote_still_adds_one_entry(): void
    {
        $list = $this->list($this->learner, SavedListType::WORDS);
        $word = $this->word('猫');
        $this->putOnList($list, SavedListType::WORDS, $word['id']);

        // The other request has already written the entry, but this one's first look still says "not there".
        $firstLook = true;
        $this->partialMock(CatalogueItemRepository::class, function ($mock) use (&$firstLook): void {
            $mock->shouldReceive('containsItem')->andReturnUsing(function (int $listId, int $itemId) use (&$firstLook): bool {
                if ($firstLook) {
                    $firstLook = false;

                    return false;
                }

                return DB::table('customlist_object')->where('list_id', $listId)->where('real_object_id', $itemId)->exists();
            });
        });
        $this->app->instance(CatalogueItemRepositoryInterface::class, $this->app->make(CatalogueItemRepository::class));

        $result = $this->add($this->token, $list->uuid, $word['uuid'])->assertOk()->json('result');

        $this->assertFalse($firstLook, 'the stale first look happened');
        $this->assertFalse($result['isError'] ?? false);
        $this->assertSame('already_on_list', $result['structuredContent']['status']);
        $this->assertSame(1, $this->entries($list, $word['id']));
    }

    public function test_an_add_and_a_remove_take_the_lists_row_lock_before_they_change_anything(): void
    {
        $list = $this->list($this->learner, SavedListType::WORDS);
        $word = $this->word('猫');
        $statements = [];
        DB::listen(function ($query) use (&$statements): void {
            $statements[] = strtolower($query->sql);
        });

        $this->add($this->token, $list->uuid, $word['uuid'])->assertOk();
        $this->remove($this->token, $list->uuid, $word['uuid'])->assertOk();

        $locks = array_keys(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'from "customlists"') && str_contains($sql, 'for update')));
        $writes = array_keys(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'insert into "customlist_object"') || str_starts_with($sql, 'delete from "customlist_object"')));

        $this->assertCount(2, $locks);
        $this->assertCount(2, $writes);
        $this->assertLessThan($writes[0], $locks[0], 'the add locks before it inserts');
        $this->assertLessThan($writes[1], $locks[1], 'the remove locks before it deletes');
    }

    public function test_the_tools_are_on_the_signed_in_server_and_not_on_the_public_one(): void
    {
        $signedIn = array_column($this->mcpCall('/mcp/my-study', $this->token, 'tools/list')->assertOk()->json('result.tools'), 'name');
        $public = array_column($this->mcpCall('/mcp/study', null, 'tools/list')->assertOk()->json('result.tools'), 'name');

        $this->assertContains('add_to_list', $signedIn);
        $this->assertContains('remove_from_list', $signedIn);
        $this->assertNotContains('add_to_list', $public);
        $this->assertNotContains('remove_from_list', $public);
        $this->assertCount(6, $public);
    }

    public function test_the_server_no_longer_says_it_only_reads(): void
    {
        $instructions = $this->mcpCall('/mcp/my-study', $this->token, 'initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => new \stdClass,
            'clientInfo' => ['name' => 'test', 'version' => '1'],
        ])->assertOk()->json('result.instructions');

        $this->assertStringNotContainsString('only reads; nothing changes', $instructions);
        $this->assertStringContainsString('add_to_list, remove_from_list and record_study_session change the learner', $instructions);
    }

    private function add(string $token, string $list, string $item): TestResponse
    {
        return $this->callTool($token, 'add_to_list', ['list' => $list, 'item' => $item]);
    }

    private function remove(string $token, string $list, string $item): TestResponse
    {
        return $this->callTool($token, 'remove_from_list', ['list' => $list, 'item' => $item]);
    }

    private function list(User $owner, SavedListType $type, bool $private = false, ?int $id = null): Catalogue
    {
        $factory = Catalogue::factory()->byUser($owner)->ofType($type);
        $attributes = $id === null ? [] : ['id' => $id];

        return ($private ? $factory->asPrivate() : $factory)->create($attributes);
    }

    private function putOnList(Catalogue $list, SavedListType $type, int $itemId): void
    {
        DB::table('customlist_object')->insert(['list_id' => $list->id, 'listtype_id' => $type->value, 'real_object_id' => $itemId]);
    }

    private function entries(Catalogue $list, int $itemId): int
    {
        return DB::table('customlist_object')->where('list_id', $list->id)->where('real_object_id', $itemId)->count();
    }

    /**
     * @return array{id: int, uuid: string}
     */
    private function word(string $word, ?int $id = null): array
    {
        $uuid = (string) Str::uuid();
        $row = [
            'uuid' => $uuid,
            'entry_sequence' => '1000000',
            'word' => $word,
            'furigana' => 'ねこ',
            'jlpt' => '-',
            'word_type' => 'noun (common) (futsuumeishi)|',
            'word_k_ele' => '[]',
            'furigana_r_ele' => '[]',
            'sense' => json_encode([[['gloss', ['cat']]]], JSON_UNESCAPED_UNICODE),
        ];

        return ['id' => (int) DB::table('japanese_word_bank_long')->insertGetId($id === null ? $row : ['id' => $id, ...$row]), 'uuid' => $uuid];
    }

    /**
     * @return array{id: int, uuid: string}
     */
    private function kanji(string $kanji, ?int $id = null): array
    {
        $uuid = (string) Str::uuid();
        $row = [
            'uuid' => $uuid,
            'kanji' => $kanji,
            'onyomi' => 'ビョウ|',
            'kunyomi' => 'ねこ|',
            'meaning' => 'cat|',
            'nanori' => '-',
            'grade' => '1',
            'stroke_count' => 11,
            'jlpt' => '1',
            'frequency' => '100',
            'radicals' => '-',
            'radical_parts' => '-',
        ];

        return ['id' => (int) DB::table('japanese_kanji_bank_long')->insertGetId($id === null ? $row : ['id' => $id, ...$row]), 'uuid' => $uuid];
    }

    /**
     * @return array{id: int, uuid: string}
     */
    private function radical(string $radical): array
    {
        $uuid = (string) Str::uuid();
        $id = (int) DB::table('japanese_radicals_bank_long')->insertGetId([
            'uuid' => $uuid,
            'radical' => $radical,
            'strokes' => 3,
            'meaning' => 'water',
            'hiragana' => 'さんずい',
        ]);

        return ['id' => $id, 'uuid' => $uuid];
    }
}
