<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Application\Study\Interfaces\Repositories\StudySessionRepositoryInterface;
use App\Application\Study\Services\StudySessionServiceInterface;
use App\Domain\Shared\Enums\ObjectTemplateType;
use App\Domain\Shared\Enums\SavedListType;
use App\Domain\Shared\Enums\UserRole;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Domain\Shared\ValueObjects\UserId;
use App\Domain\Shared\ValueObjects\UserName;
use App\Domain\Study\DTOs\FinishedSessionDTO;
use App\Domain\Study\DTOs\StoredFinishedSession;
use App\Domain\Study\DTOs\StudyAttemptDTO;
use App\Domain\Study\Enums\AnswerMode;
use App\Domain\Study\Enums\FlashcardField;
use App\Domain\Study\Enums\ScriptStrictness;
use App\Domain\Study\Models\StudySession;
use App\Domain\Study\ValueObjects\FlashcardQuestion;
use App\Infrastructure\Persistence\Models\Catalogue;
use App\Infrastructure\Persistence\Models\StudySession as StudySessionModel;
use App\Infrastructure\Persistence\Models\User;
use App\Infrastructure\Persistence\Repositories\StudySessionMapper;
use App\Infrastructure\Persistence\Repositories\StudySessionRepository;
use App\Mcp\Tools\RecordStudySessionTool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * `record_study_session` over the real sign-in: a finished quiz becomes one completed study session
 * with one attempt per answer, saved whole or not at all, and saved once however often the call repeats.
 */
final class RecordStudySessionToolTest extends TestCase
{
    use ConnectsAnAssistant;
    use RefreshDatabase;
    use SeedsBaselineData;

    private const NOT_FOUND = 'No list with that id. Use find_decks or my_lists to get one.';

    private User $learner;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->learner = User::factory()->create();
        $this->token = $this->connectAssistant($this->learner)['access_token'];
    }

    public function test_the_tool_says_it_changes_data_and_is_safe_to_repeat(): void
    {
        $tool = app(RecordStudySessionTool::class)->toArray();

        $this->assertSame('record_study_session', $tool['name']);
        $this->assertFalse($tool['annotations']['readOnlyHint'] ?? false);
        $this->assertFalse($tool['annotations']['destructiveHint']);
        $this->assertTrue($tool['annotations']['idempotentHint']);
        $this->assertFalse($tool['annotations']['openWorldHint']);
        $this->assertSame(['deck', 'key', 'answers', 'prompt', 'answer', 'mode'], array_keys($tool['inputSchema']['properties']));
        $this->assertSame(['deck', 'key', 'answers'], $tool['inputSchema']['required']);
        $this->assertSame(30, $tool['inputSchema']['properties']['answers']['maxItems']);
        $this->assertSame(['status', 'session', 'message'], array_keys($tool['outputSchema']['properties']));
    }

    public function test_a_finished_quiz_is_saved_as_one_completed_session_with_one_attempt_per_answer(): void
    {
        $quiz = $this->quizList($this->learner);

        $result = $this->record($this->token, $quiz, 'quiz-0001', [
            $this->answer($quiz['items'][0], correct: true, given: 'one'),
            $this->answer($quiz['items'][1], correct: false, given: 'wrong'),
            $this->answer($quiz['items'][2], correct: true, given: 'three', ms: 2500),
        ])->assertOk()->json('result.structuredContent');

        $this->assertSame('saved', $result['status']);
        $this->assertSame($quiz['list']->uuid, $result['session']['list']['uuid']);
        $this->assertSame(3, $result['session']['cards']);
        $this->assertSame(2, $result['session']['correct']);
        $this->assertNotEmpty($result['session']['completed_at']);

        $session = StudySessionModel::query()->where('uuid', $result['session']['uuid'])->sole();
        $this->assertSame($this->learner->id, $session->user_id);
        $this->assertSame($quiz['list']->id, $session->catalogue_id);
        $this->assertSame(3, $session->card_count);
        $this->assertSame(2, $session->correct_count);
        $this->assertNotNull($session->completed_at);
        $this->assertSame(['character', 'meaning', 'typed'], [$session->prompt_field, $session->answer_field, $session->answer_mode]);
        $this->assertSame(1, StudySessionModel::query()->count());

        $attempts = DB::table('study_attempts')->where('session_id', $session->id)->orderBy('item_id')->get();
        $this->assertCount(3, $attempts);
        $this->assertSame(array_column($quiz['items'], 'id'), $attempts->pluck('item_id')->map(fn ($id): int => (int) $id)->all());
        $this->assertSame([true, false, true], $attempts->pluck('is_correct')->map(fn ($v): bool => (bool) $v)->all());
        $this->assertSame('wrong', $attempts[1]->given_answer);
        $this->assertSame(['meaning of 二'], json_decode($attempts[1]->expected_answers, true));
        $this->assertSame(2500, (int) $attempts[2]->response_ms);
        $this->assertSame(1, (int) $attempts[0]->attempt_no);
        $this->assertSame(ObjectTemplateType::KANJI->value, $attempts[0]->entity_type_uuid);
    }

    public function test_the_same_key_twice_saves_once_and_returns_the_first_result(): void
    {
        $quiz = $this->quizList($this->learner);
        $answers = [$this->answer($quiz['items'][0], correct: true), $this->answer($quiz['items'][1], correct: false)];

        $first = $this->record($this->token, $quiz, 'quiz-0002', $answers)->assertOk()->json('result.structuredContent');
        $again = $this->record($this->token, $quiz, 'quiz-0002', array_reverse($answers))->assertOk()->json('result');

        $this->assertFalse($again['isError'] ?? false);
        $this->assertSame('already_saved', $again['structuredContent']['status']);
        $this->assertSame($first['session'], $again['structuredContent']['session']);
        $this->assertSame(1, StudySessionModel::query()->count());
        $this->assertSame(2, DB::table('study_attempts')->count());
    }

    public function test_the_same_key_with_other_content_is_refused_and_the_first_quiz_stays_as_it_was(): void
    {
        $quiz = $this->quizList($this->learner);
        $first = $this->record($this->token, $quiz, 'quiz-0003', [$this->answer($quiz['items'][0], correct: true)])
            ->assertOk()->json('result.structuredContent');

        $other = $this->record($this->token, $quiz, 'quiz-0003', [$this->answer($quiz['items'][0], correct: false)])
            ->assertOk()->json('result');

        $this->assertTrue($other['isError']);
        $this->assertStringContainsString('already used to save a different quiz', $other['content'][0]['text']);
        $this->assertSame(1, StudySessionModel::query()->count());
        $this->assertSame(1, (int) StudySessionModel::query()->sole()->correct_count);
        $this->assertSame($first['session']['uuid'], StudySessionModel::query()->sole()->uuid);
    }

    public function test_the_key_belongs_to_the_learner_so_another_learner_may_use_the_same_text(): void
    {
        $quiz = $this->quizList($this->learner, public: true);
        $other = User::factory()->create();
        $otherToken = $this->connectAssistant($other)['access_token'];
        $answers = [$this->answer($quiz['items'][0], correct: true)];

        $mine = $this->record($this->token, $quiz, 'shared-key', $answers)->assertOk()->json('result.structuredContent');
        $theirs = $this->record($otherToken, $quiz, 'shared-key', $answers)->assertOk()->json('result.structuredContent');

        $this->assertSame('saved', $mine['status']);
        $this->assertSame('saved', $theirs['status']);
        $this->assertNotSame($mine['session']['uuid'], $theirs['session']['uuid']);
        $this->assertSame([$other->id], StudySessionModel::query()->where('uuid', $theirs['session']['uuid'])->pluck('user_id')->all());
    }

    public function test_a_quiz_on_a_public_list_of_someone_else_is_saved_for_the_caller(): void
    {
        $quiz = $this->quizList(User::factory()->create(), public: true);

        $result = $this->record($this->token, $quiz, 'quiz-0004', [$this->answer($quiz['items'][0], correct: true)])
            ->assertOk()->json('result.structuredContent');

        $this->assertSame('saved', $result['status']);
        $this->assertSame($this->learner->id, StudySessionModel::query()->sole()->user_id);
    }

    public function test_another_learners_private_list_answers_like_a_list_that_does_not_exist_whoever_asks(): void
    {
        $theirs = $this->quizList(User::factory()->create(), public: false);
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::ADMIN->value);
        $adminToken = $this->connectAssistant($admin)['access_token'];
        $missing = ['list' => (object) ['uuid' => (string) Str::uuid()], 'items' => $theirs['items']];

        foreach ([$this->token, $adminToken] as $token) {
            $refused = $this->record($token, $theirs, 'quiz-0005', [$this->answer($theirs['items'][0], correct: true)])->assertOk()->json('result');
            $unknown = $this->record($token, $missing, 'quiz-0005', [$this->answer($theirs['items'][0], correct: true)])->assertOk()->json('result');

            $this->assertTrue($refused['isError']);
            $this->assertSame(self::NOT_FOUND, $refused['content'][0]['text']);
            $this->assertSame($unknown, $refused);
        }

        $this->assertSame(0, StudySessionModel::query()->count());
    }

    public function test_an_item_that_is_not_on_the_list_stores_nothing_and_is_named(): void
    {
        $quiz = $this->quizList($this->learner);
        $stranger = $this->kanji('犬', 'dog');

        $result = $this->record($this->token, $quiz, 'quiz-0006', [
            $this->answer($quiz['items'][0], correct: true),
            $this->answer($stranger, correct: true),
        ])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertStringContainsString('犬', $result['content'][0]['text']);
        $this->assertStringContainsString($stranger['uuid'], $result['content'][0]['text']);
        $this->assertStringContainsString('not on this list', $result['content'][0]['text']);
        $this->assertSame(0, StudySessionModel::query()->count());
        $this->assertSame(0, DB::table('study_attempts')->count());
    }

    public function test_an_item_of_the_wrong_kind_or_an_unknown_uuid_stores_nothing_and_is_named(): void
    {
        $quiz = $this->quizList($this->learner);
        $word = $this->word('猫');
        $unknown = ['uuid' => (string) Str::uuid(), 'id' => 0];

        foreach ([$word, $unknown] as $item) {
            $result = $this->record($this->token, $quiz, 'quiz-0007', [$this->answer($quiz['items'][0], correct: true), $this->answer($item, correct: true)])
                ->assertOk()->json('result');

            $this->assertTrue($result['isError']);
            $this->assertStringContainsString($item['uuid'], $result['content'][0]['text']);
        }

        $this->assertSame(0, StudySessionModel::query()->count());
    }

    public function test_the_number_of_answers_is_limited_and_each_card_is_answered_once(): void
    {
        $quiz = $this->quizList($this->learner);
        $one = $this->answer($quiz['items'][0], correct: true);

        $none = $this->record($this->token, $quiz, 'quiz-0008', [])->assertOk()->json('result');
        $many = $this->record($this->token, $quiz, 'quiz-0008', array_fill(0, 31, $one))->assertOk()->json('result');
        $twice = $this->record($this->token, $quiz, 'quiz-0008', [$one, $one])->assertOk()->json('result');

        foreach ([$none, $many, $twice] as $result) {
            $this->assertTrue($result['isError']);
            $this->assertStringStartsWith('answers', $result['content'][0]['text']);
        }

        $this->assertSame(0, StudySessionModel::query()->count());
    }

    public function test_a_bad_key_or_deck_is_an_error_naming_the_field(): void
    {
        $quiz = $this->quizList($this->learner);
        $answers = [$this->answer($quiz['items'][0], correct: true)];

        foreach (['', 'short', str_repeat('k', 65), 'has space in it'] as $key) {
            $result = $this->record($this->token, $quiz, $key, $answers)->assertOk()->json('result');

            $this->assertTrue($result['isError']);
            $this->assertStringStartsWith('key:', $result['content'][0]['text']);
        }

        $result = $this->callTool($this->token, 'record_study_session', ['deck' => 'not-a-uuid', 'key' => 'quiz-0009', 'answers' => $answers])->assertOk()->json('result');
        $this->assertStringStartsWith('deck:', $result['content'][0]['text']);
    }

    public function test_a_failure_while_saving_the_attempts_leaves_no_session_behind(): void
    {
        $quiz = $this->quizList($this->learner);
        $service = app(StudySessionServiceInterface::class);
        $user = new AuthenticatedUser(UserId::from($this->learner->id), new EntityId($this->learner->uuid), UserName::from($this->learner->name), isAdmin: false);

        $result = $service->recordFinishedSession(new FinishedSessionDTO(
            catalogueUuid: new EntityId($quiz['list']->uuid),
            question: new FlashcardQuestion(FlashcardField::CHARACTER, FlashcardField::MEANING, AnswerMode::TYPED, ScriptStrictness::LENIENT),
            key: 'quiz-0010',
            attempts: [
                new StudyAttemptDTO($quiz['items'][0]['id'], 1, 'one', ['meaning of 一'], true, null),
                // Not valid UTF-8, so the second attempt cannot be written after the session and the first attempt are.
                new StudyAttemptDTO($quiz['items'][1]['id'], 1, 'two', ["\xB1\x31"], false, null),
            ],
        ), $user);

        $this->assertTrue($result->isFailure());
        $this->assertSame(0, StudySessionModel::query()->count());
        $this->assertSame(0, DB::table('study_attempts')->count());
    }

    public function test_a_repeat_that_looked_before_the_first_call_wrote_still_returns_the_first_session(): void
    {
        $quiz = $this->quizList($this->learner);
        $answers = [$this->answer($quiz['items'][0], correct: true)];
        $first = $this->record($this->token, $quiz, 'quiz-0011', $answers)->assertOk()->json('result.structuredContent');

        // The other call has already written the session, but this one's first look at the key still says "not there".
        $real = new StudySessionRepository(new StudySessionMapper);
        $looks = new \ArrayObject(['n' => 0]);
        $this->app->instance(StudySessionRepositoryInterface::class, new class($real, $looks) implements StudySessionRepositoryInterface
        {
            public function __construct(private StudySessionRepositoryInterface $real, private \ArrayObject $looks)
            {
            }

            public function create(StudySession $session): StudySession
            {
                return $this->real->create($session);
            }

            public function findByUuid(EntityId $uuid): ?StudySession
            {
                return $this->real->findByUuid($uuid);
            }

            public function recordAttempt(int $sessionId, ObjectTemplateType $itemType, StudyAttemptDTO $attempt): bool
            {
                return $this->real->recordAttempt($sessionId, $itemType, $attempt);
            }

            public function complete(int $sessionId, int $correctCount): StudySession
            {
                return $this->real->complete($sessionId, $correctCount);
            }

            public function findByClientKey(int $userId, string $key): ?StoredFinishedSession
            {
                return $this->looks['n']++ === 0 ? null : $this->real->findByClientKey($userId, $key);
            }

            public function saveFinished(StudySession $session, ObjectTemplateType $itemType, array $attempts, string $key, string $fingerprint): ?StudySession
            {
                return $this->real->saveFinished($session, $itemType, $attempts, $key, $fingerprint);
            }
        });

        $again = $this->record($this->token, $quiz, 'quiz-0011', $answers)->assertOk()->json('result');

        $this->assertSame(2, $looks['n'], 'it looked once before writing and once after the write found the key taken');
        $this->assertFalse($again['isError'] ?? false);
        $this->assertSame('already_saved', $again['structuredContent']['status']);
        $this->assertSame($first['session']['uuid'], $again['structuredContent']['session']['uuid']);
        $this->assertSame(1, StudySessionModel::query()->count());
    }

    public function test_a_database_error_while_looking_up_the_key_is_answered_with_the_try_later_text(): void
    {
        $quiz = $this->quizList($this->learner);
        $this->mock(StudySessionRepositoryInterface::class, function ($mock): void {
            $mock->shouldReceive('findByClientKey')->andThrow(new \RuntimeException('column "client_key" does not exist'));
        });

        $result = $this->record($this->token, $quiz, 'quiz-0014', [$this->answer($quiz['items'][0], correct: true)])->assertOk()->json('result');

        $this->assertTrue($result['isError']);
        $this->assertSame('The quiz could not be saved right now. Try again later.', $result['content'][0]['text']);
    }

    public function test_no_answer_carries_an_integer_id(): void
    {
        $quiz = $this->quizList($this->learner, listId: 765432, itemIds: [987651, 987652, 987653]);
        $stranger = $this->kanji('犬', 'dog', id: 987659);
        $answers = [$this->answer($quiz['items'][0], correct: true)];

        $bodies = [
            $this->record($this->token, $quiz, 'quiz-0012', $answers),
            $this->record($this->token, $quiz, 'quiz-0012', $answers),
            $this->record($this->token, $quiz, 'quiz-0012', [$this->answer($quiz['items'][0], correct: false)]),
            $this->record($this->token, $quiz, 'quiz-0013', [$this->answer($stranger, correct: true)]),
        ];

        foreach ($bodies as $response) {
            $json = $response->assertOk()->getContent();

            foreach ([765432, 987651, 987652, 987653, 987659] as $id) {
                $this->assertStringNotContainsString((string) $id, $json);
            }
        }
    }

    public function test_the_tool_is_on_the_signed_in_server_only(): void
    {
        $signedIn = array_column($this->mcpCall('/mcp/my-study', $this->token, 'tools/list')->assertOk()->json('result.tools'), 'name');
        $public = array_column($this->mcpCall('/mcp/study', null, 'tools/list')->assertOk()->json('result.tools'), 'name');

        $this->assertContains('record_study_session', $signedIn);
        $this->assertNotContains('record_study_session', $public);
        $this->assertEqualsCanonicalizing(['lookup_word', 'lookup_kanji', 'find_articles', 'read_article', 'find_decks', 'get_flashcards'], $public);
    }

    public function test_the_signed_in_cards_name_their_items_and_the_public_output_is_otherwise_the_same(): void
    {
        $quiz = $this->quizList($this->learner, public: true);
        $arguments = ['deck' => $quiz['list']->uuid, 'count' => 3, 'seed' => 7];

        $signedIn = $this->callTool($this->token, 'get_flashcards', $arguments)->assertOk()->json('result.structuredContent');
        $publicResponse = $this->callTool(null, 'get_flashcards', $arguments, '/mcp/study')->assertOk();
        $public = $publicResponse->json('result.structuredContent');

        $this->assertEqualsCanonicalizing(array_column($quiz['items'], 'uuid'), array_column($signedIn['cards'], 'item'));
        $this->assertSame(['prompt', 'hint', 'answer', 'accepted_answers', 'options', 'level'], array_keys($public['cards'][0]));

        $withoutItems = $signedIn;
        $withoutItems['cards'] = array_map(fn (array $card): array => array_diff_key($card, ['item' => 1]), $signedIn['cards']);
        $this->assertSame(json_encode($public), json_encode($withoutItems), 'byte for byte, once the item uuids are taken out');
    }

    public function test_the_new_columns_are_optional_so_a_release_without_them_still_saves_sessions(): void
    {
        $this->assertTrue(Schema::hasColumns('study_sessions', ['client_key', 'client_fingerprint']));

        // What the previous release writes: no key, no fingerprint. Many such rows per learner must be allowed.
        $user = User::factory()->create();
        StudySessionModel::factory()->byUser($user)->count(2)->create();

        $this->assertSame(2, StudySessionModel::query()->where('user_id', $user->id)->whereNull('client_key')->count());
    }

    /**
     * @param array{list: object, items: array<int, array{id: int, uuid: string}>} $quiz
     * @param array<int, array<string, mixed>> $answers
     */
    private function record(string $token, array $quiz, string $key, array $answers): TestResponse
    {
        return $this->callTool($token, 'record_study_session', ['deck' => $quiz['list']->uuid, 'key' => $key, 'answers' => $answers]);
    }

    /**
     * @param array{id: int, uuid: string} $item
     *
     * @return array<string, mixed>
     */
    private function answer(array $item, bool $correct, ?string $given = null, ?int $ms = null): array
    {
        $answer = ['item' => $item['uuid'], 'correct' => $correct, 'given_answer' => $given ?? 'a reply', 'accepted_answers' => ['meaning of '.($item['char'] ?? '一')]];

        return $ms === null ? $answer : $answer + ['response_ms' => $ms];
    }

    /**
     * A kanji list holding 一二三, one of each.
     *
     * @param array<int, int>|null $itemIds
     *
     * @return array{list: Catalogue, items: array<int, array{id: int, uuid: string, char: string}>}
     */
    private function quizList(User $owner, bool $public = false, ?int $listId = null, ?array $itemIds = null): array
    {
        $factory = Catalogue::factory()->byUser($owner)->ofType(SavedListType::KANJIS);
        $list = ($public ? $factory : $factory->asPrivate())->create($listId === null ? [] : ['id' => $listId]);
        $items = [];

        foreach (['一', '二', '三'] as $index => $char) {
            $item = $this->kanji($char, "meaning of {$char}", $itemIds[$index] ?? null);
            $items[] = $item;
            DB::table('customlist_object')->insert(['list_id' => $list->id, 'listtype_id' => SavedListType::KANJIS->value, 'real_object_id' => $item['id']]);
        }

        return ['list' => $list, 'items' => $items];
    }

    /**
     * @return array{id: int, uuid: string, char: string}
     */
    private function kanji(string $char, string $meaning, ?int $id = null): array
    {
        $uuid = (string) Str::uuid();
        $row = [
            'uuid' => $uuid,
            'kanji' => $char,
            'onyomi' => 'ジ|',
            'kunyomi' => 'あざ|',
            'meaning' => "{$meaning}|",
            'nanori' => '-',
            'grade' => '1',
            'stroke_count' => 8,
            'jlpt' => '5',
            'frequency' => '100',
            'radicals' => '-',
            'radical_parts' => '-',
        ];

        return ['id' => (int) DB::table('japanese_kanji_bank_long')->insertGetId($id === null ? $row : ['id' => $id, ...$row]), 'uuid' => $uuid, 'char' => $char];
    }

    /**
     * @return array{id: int, uuid: string}
     */
    private function word(string $word): array
    {
        $uuid = (string) Str::uuid();
        $id = (int) DB::table('japanese_word_bank_long')->insertGetId([
            'uuid' => $uuid,
            'entry_sequence' => '1000000',
            'word' => $word,
            'furigana' => 'ねこ',
            'jlpt' => '-',
            'word_type' => 'noun (common) (futsuumeishi)|',
            'word_k_ele' => '[]',
            'furigana_r_ele' => '[]',
            'sense' => json_encode([[['gloss', ['cat']]]], JSON_UNESCAPED_UNICODE),
        ]);

        return ['id' => $id, 'uuid' => $uuid];
    }
}
