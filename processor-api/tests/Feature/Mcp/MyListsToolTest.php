<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Domain\Shared\Enums\SavedListType;
use App\Domain\Shared\Enums\UserRole;
use App\Infrastructure\Persistence\Models\Catalogue;
use App\Infrastructure\Persistence\Models\User;
use App\Mcp\Tools\MyListsTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * `my_lists` over the real sign-in, so the learner it answers for is the one the token names.
 *
 * AC-5: nothing of another learner's is returned, and the same holds when the caller is an admin.
 */
final class MyListsToolTest extends TestCase
{
    use ConnectsAnAssistant;
    use RefreshDatabase;
    use SeedsBaselineData;

    private User $learner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->learner = User::factory()->create();
        $this->token = $this->connectAssistant($this->learner)['access_token'];
    }

    public function test_the_tool_is_read_only_and_requires_a_kind_of_the_three(): void
    {
        $tool = app(MyListsTool::class)->toArray();

        $this->assertSame('my_lists', $tool['name']);
        $this->assertTrue($tool['annotations']['readOnlyHint']);

        $input = $tool['inputSchema'];
        $this->assertSame(['kind', 'limit', 'page'], array_keys($input['properties']));
        $this->assertSame(['kind'], $input['required']);
        $this->assertSame(['kanji', 'words', 'radicals'], $input['properties']['kind']['enum']);
        $this->assertSame(5, $input['properties']['limit']['default']);
        $this->assertSame(20, $input['properties']['limit']['maximum']);

        $this->assertSame(
            ['uuid', 'title', 'description', 'kind', 'items_count', 'is_public'],
            array_keys($tool['outputSchema']['properties']['results']['items']['properties']),
        );
    }

    public function test_private_and_public_lists_of_the_learner_are_returned_with_whether_they_are_public(): void
    {
        $private = $this->list($this->learner, SavedListType::WORDS, ['title' => 'Private words'], private: true);
        $public = $this->list($this->learner, SavedListType::WORDS, ['title' => 'Public words']);

        $lists = $this->myLists('words');

        $this->assertEqualsCanonicalizing([$private->uuid, $public->uuid], array_column($lists['results'], 'uuid'));
        $byUuid = array_column($lists['results'], null, 'uuid');
        $this->assertFalse($byUuid[$private->uuid]['is_public']);
        $this->assertTrue($byUuid[$public->uuid]['is_public']);
        $this->assertSame('words', $byUuid[$public->uuid]['kind']);
        $this->assertSame(2, $lists['total']);
    }

    public function test_the_kind_filters_and_items_are_counted(): void
    {
        $kanji = $this->list($this->learner, SavedListType::KANJIS, ['title' => 'Kanji list']);
        $this->list($this->learner, SavedListType::RADICALS, ['title' => 'Radical list']);
        $this->list($this->learner, SavedListType::SENTENCES, ['title' => 'Sentence list']);

        foreach ([11, 12, 13] as $itemId) {
            DB::table('customlist_object')->insert(['list_id' => $kanji->id, 'listtype_id' => SavedListType::KANJIS->value, 'real_object_id' => $itemId]);
        }

        $lists = $this->myLists('kanji');

        $this->assertSame(['Kanji list'], array_column($lists['results'], 'title'));
        $this->assertSame(3, $lists['results'][0]['items_count']);
        $this->assertSame(['Radical list'], array_column($this->myLists('radicals')['results'], 'title'));
    }

    public function test_lists_are_paged_and_has_more_says_when_another_page_exists(): void
    {
        foreach (range(1, 3) as $number) {
            $this->list($this->learner, SavedListType::KANJIS, ['title' => "List {$number}"]);
        }

        $first = $this->myLists('kanji', ['limit' => 2]);
        $second = $this->myLists('kanji', ['limit' => 2, 'page' => 2]);

        $this->assertCount(2, $first['results']);
        $this->assertTrue($first['has_more']);
        $this->assertSame(3, $first['total']);
        $this->assertCount(1, $second['results']);
        $this->assertFalse($second['has_more']);
        $this->assertEmpty(array_intersect(array_column($first['results'], 'uuid'), array_column($second['results'], 'uuid')));
    }

    public function test_a_learner_with_no_lists_gets_an_empty_page(): void
    {
        $lists = $this->myLists('kanji');

        $this->assertSame(['results' => [], 'total' => 0, 'has_more' => false], $lists);
    }

    public function test_nothing_of_another_learner_is_returned_private_or_public(): void
    {
        $other = User::factory()->create();
        $this->list($other, SavedListType::KANJIS, ['title' => "Other's private"], private: true);
        $this->list($other, SavedListType::KANJIS, ['title' => "Other's public"]);
        $mine = $this->list($this->learner, SavedListType::KANJIS, ['title' => 'Mine']);

        $this->assertSame([$mine->uuid], array_column($this->myLists('kanji')['results'], 'uuid'));
    }

    public function test_an_admin_who_signs_in_an_assistant_sees_only_their_own_lists(): void
    {
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::ADMIN->value);
        $adminLists = $this->list($admin, SavedListType::KANJIS, ['title' => 'Admin list']);
        $this->list($this->learner, SavedListType::KANJIS, ['title' => "Learner's private"], private: true);

        $token = $this->connectAssistant($admin)['access_token'];

        $lists = $this->callTool($token, 'my_lists', ['kind' => 'kanji'])->assertOk()->json('result.structuredContent');

        $this->assertSame([$adminLists->uuid], array_column($lists['results'], 'uuid'));
    }

    public function test_an_invalid_kind_is_an_error_naming_the_field(): void
    {
        foreach ([[], ['kind' => 'sentences'], ['kind' => 'KANJI'], ['kind' => ['kanji']]] as $arguments) {
            $result = $this->callTool($this->token, 'my_lists', $arguments)->assertOk()->json('result');

            $this->assertTrue($result['isError']);
            $this->assertStringContainsString('kind:', $result['content'][0]['text']);
        }
    }

    public function test_the_calls_of_one_learner_are_limited_and_another_learner_is_not_affected(): void
    {
        config(['study_mcp.user_rate_per_minute' => 2]);
        $other = $this->connectAssistant(User::factory()->create())['access_token'];

        $this->callTool($this->token, 'my_lists', ['kind' => 'kanji'])->assertOk();
        $this->callTool($this->token, 'my_lists', ['kind' => 'kanji'])->assertOk();

        $rejected = $this->callTool($this->token, 'my_lists', ['kind' => 'kanji']);
        $rejected->assertStatus(429);
        $this->assertTrue($rejected->headers->has('Retry-After'));

        $this->callTool($other, 'my_lists', ['kind' => 'kanji'])->assertOk();
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function myLists(string $kind, array $arguments = []): array
    {
        return $this->callTool($this->token, 'my_lists', ['kind' => $kind, ...$arguments])
            ->assertOk()
            ->json('result.structuredContent');
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function list(User $owner, SavedListType $type, array $attributes = [], bool $private = false): Catalogue
    {
        $factory = Catalogue::factory()->byUser($owner)->ofType($type);

        return ($private ? $factory->asPrivate() : $factory)->create($attributes);
    }
}
