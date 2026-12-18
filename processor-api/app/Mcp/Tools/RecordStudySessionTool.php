<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Application\Catalogues\Services\CatalogueServiceInterface;
use App\Application\JapaneseMaterial\Services\DictionaryItemLookupServiceInterface;
use App\Application\Study\Services\StudySessionServiceInterface;
use App\Domain\Catalogues\Models\Catalogue;
use App\Domain\Shared\Enums\SavedListType;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Domain\Study\DTOs\FinishedSessionDTO;
use App\Domain\Study\DTOs\RecordedSessionDTO;
use App\Domain\Study\DTOs\StudyAttemptDTO;
use App\Domain\Study\Enums\AnswerMode;
use App\Domain\Study\Enums\FlashcardField;
use App\Domain\Study\Enums\ScriptStrictness;
use App\Domain\Study\ValueObjects\FlashcardQuestion;
use App\Mcp\Support\ToolFailure;
use App\Shared\Enums\HttpStatus;
use App\Shared\Results\Result;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;

/**
 * A learner is always present: the route's guard has already refused anyone else, and answering as if they
 * had no lists would hide a wiring mistake. A missing list and a private list of someone else answer the same,
 * so nothing says which lists exist.
 */
#[Name('record_study_session')]
#[Title('Save a finished quiz as a study session')]
#[Description(<<<'TEXT'
Save a quiz the learner has finished, as one study session on their account. This changes the learner's data. Call it once, after the last card, not after each card.
deck is the list's uuid, the same one passed to get_flashcards. prompt, answer and mode are the ones used for get_flashcards (the defaults are character, meaning and typed).
answers has one entry per card asked, at most 30, each card at most once. Each entry has item (the card's item uuid from get_flashcards), correct (whether you judged the reply right), given_answer (what the learner replied, null if nothing), accepted_answers (the card's accepted_answers) and, if you know it, response_ms. The server does not grade: correct is your judgement.
key is any text of 8 to 64 letters, digits, dots, dashes, underscores or colons that you make up once per quiz, for example a new uuid. Send the same key if you repeat the call, for example after a timeout: the quiz is saved once and the first result comes back with status already_saved. Use a new key for each new quiz. The same key with different answers is refused.
Either every answer is saved or none is. An answer for an item that is not on the list saves nothing and the error names the item.
Only a list the learner may see can be quizzed, and the session is saved for the learner either way. The list's own kind and the item's kind must match.
Ask the learner before saving, unless they asked you to.
TEXT)]
#[IsDestructive(false)]
#[IsIdempotent]
#[IsOpenWorld(false)]
class RecordStudySessionTool extends Tool
{
    private const NOT_FOUND_MESSAGE = 'No list with that id. Use find_decks or my_lists to get one.';

    private const TRY_LATER = 'The quiz could not be saved right now. Try again later.';

    private const MAX_RESPONSE_MS = 3_600_000;

    private const KEY_PATTERN = '/^[A-Za-z0-9._:-]{8,64}$/';

    public function handle(
        Request $request,
        CatalogueServiceInterface $catalogues,
        DictionaryItemLookupServiceInterface $dictionary,
        StudySessionServiceInterface $sessions,
        CurrentUserProviderInterface $currentUser,
    ): Response|ResponseFactory {
        try {
            $input = $request->validate($this->rules(), $this->messages());
        } catch (ValidationException $exception) {
            return ToolFailure::fromValidation($exception);
        }

        $answers = $input['answers'];
        $items = array_column($answers, 'item');

        if (count(array_unique($items)) !== count($items)) {
            return ToolFailure::fromValidation(ValidationException::withMessages(['answers' => ['each card can be answered once: an item appears twice.']]));
        }

        $prompt = FlashcardField::from($input['prompt'] ?? FlashcardField::CHARACTER->value);
        $answerField = FlashcardField::from($input['answer'] ?? FlashcardField::MEANING->value);
        $mode = AnswerMode::from($input['mode'] ?? AnswerMode::TYPED->value);

        $broken = $this->questionRuleErrors($prompt, $answerField, $mode);

        if ($broken !== []) {
            return ToolFailure::fromValidation(ValidationException::withMessages($broken));
        }

        $learner = $currentUser->currentAuthenticatedUser();

        if ($learner === null) {
            return Response::error('Sign in to save a quiz.');
        }

        $deck = new EntityId($input['deck']);
        $viewable = $catalogues->getViewableCatalogue($deck, $learner);

        if ($viewable->isFailure()) {
            return $this->failureOf($viewable);
        }

        /** @var Catalogue $catalogue */
        $catalogue = $viewable->getData();
        $held = FlashcardQuestion::baseType($catalogue->getType());

        if ($held === null) {
            return Response::error('Only quizzes on lists of kanji, words or radicals can be saved.');
        }

        $named = $this->attemptsOf($answers, $held, $catalogue, $catalogues, $dictionary);

        if ($named instanceof Response) {
            return $named;
        }

        $result = $sessions->recordFinishedSession(new FinishedSessionDTO(
            catalogueUuid: $deck,
            question: new FlashcardQuestion($prompt, $answerField, $mode, ScriptStrictness::LENIENT),
            key: $input['key'],
            attempts: $named,
        ), $learner);

        if ($result->isFailure()) {
            return $this->failureOf($result);
        }

        /** @var RecordedSessionDTO $recorded */
        $recorded = $result->getData();

        return $this->respond($recorded, $catalogue);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        $fields = $this->fieldNames();

        return [
            'deck' => $schema->string()
                ->description('The uuid of the list that was quizzed, as get_flashcards returned it in deck.uuid.')
                ->required(),
            'key' => $schema->string()
                ->description('Text you make up once per quiz, 8 to 64 letters, digits, dots, dashes, underscores or colons. Send the same key to repeat the call safely.')
                ->min(8)
                ->max(64)
                ->required(),
            'answers' => $schema->array()
                ->description('One entry per card asked, at most '.FinishedSessionDTO::MAX_ANSWERS.', each card once.')
                ->min(1)
                ->max(FinishedSessionDTO::MAX_ANSWERS)
                ->items($schema->object([
                    'item' => $schema->string()->description("The card's item uuid, from get_flashcards.")->required(),
                    'correct' => $schema->boolean()->description('Whether the learner\'s reply was right, as you judged it.')->required(),
                    'given_answer' => $schema->string()->nullable()->description('What the learner replied, or null.'),
                    'accepted_answers' => $schema->array()->items($schema->string())->description("The card's accepted_answers.")->required(),
                    'response_ms' => $schema->integer()->nullable()->description('How long the learner took, in milliseconds, if you know.'),
                ]))
                ->required(),
            'prompt' => $schema->string()
                ->description('What each card showed, as passed to get_flashcards: '.implode(', ', $fields).'.')
                ->enum($fields)
                ->default(FlashcardField::CHARACTER->value),
            'answer' => $schema->string()
                ->description('What each card asked for, as passed to get_flashcards: '.implode(', ', $fields).'.')
                ->enum($fields)
                ->default(FlashcardField::MEANING->value),
            'mode' => $schema->string()
                ->description('How the learner answered, as passed to get_flashcards: typed or options.')
                ->enum($this->modeNames())
                ->default(AnswerMode::TYPED->value),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function outputSchema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->string()
                ->enum(['saved', 'already_saved'])
                ->description('saved when this call saved the quiz; already_saved when the same key had saved it before and nothing changed.')
                ->required(),
            'session' => $schema->object([
                'uuid' => $schema->string()->description('Identifies the saved session.')->required(),
                'list' => $schema->object([
                    'uuid' => $schema->string()->required(),
                    'title' => $schema->string()->required(),
                ])->required(),
                'cards' => $schema->integer()->description('How many answers were saved.')->required(),
                'correct' => $schema->integer()->description('How many of them were right.')->required(),
                'completed_at' => $schema->string()->description('When the session was saved, as an ISO 8601 time.')->required(),
            ])->required(),
            'message' => $schema->string()->description('A sentence to tell the learner what happened.')->required(),
        ];
    }

    /**
     * Resolves each answer's item uuid to the list's own item and checks it belongs on the list.
     * The first answer that cannot be saved ends the call, and the error names that item.
     *
     * @param array<int, array<string, mixed>> $answers
     *
     * @return list<StudyAttemptDTO>|Response
     */
    private function attemptsOf(
        array $answers,
        SavedListType $held,
        Catalogue $catalogue,
        CatalogueServiceInterface $catalogues,
        DictionaryItemLookupServiceInterface $dictionary,
    ): array|Response {
        $listed = $catalogues->getCatalogueItemIds($catalogue->getIdValue());

        if ($listed->isFailure()) {
            return Response::error(self::TRY_LATER);
        }

        $onTheList = array_flip($listed->getData());
        $title = (string) $catalogue->getTitle();
        $attempts = [];

        foreach ($answers as $answer) {
            $item = $dictionary->findByUuid(new EntityId($answer['item']));

            if ($item === null) {
                return Response::error("Item {$answer['item']} is not a kanji, word or radical. Nothing was saved.");
            }

            if ($item->family !== $held) {
                return Response::error("Item {$item->label} ({$answer['item']}) is not of the kind this list holds. Nothing was saved.");
            }

            if (! isset($onTheList[$item->id])) {
                return Response::error("Item {$item->label} ({$answer['item']}) is not on this list ({$title}). Nothing was saved.");
            }

            $attempts[] = new StudyAttemptDTO(
                itemId: $item->id,
                attemptNo: 1,
                givenAnswer: isset($answer['given_answer']) ? (string) $answer['given_answer'] : null,
                expectedAnswers: array_values(array_map('strval', $answer['accepted_answers'])),
                isCorrect: (bool) $answer['correct'],
                responseMs: isset($answer['response_ms']) ? (int) $answer['response_ms'] : null,
            );
        }

        return $attempts;
    }

    private function respond(RecordedSessionDTO $recorded, Catalogue $catalogue): Response|ResponseFactory
    {
        $session = $recorded->session;
        $status = $recorded->alreadySaved ? 'already_saved' : 'saved';
        $title = (string) $catalogue->getTitle();
        $correct = (int) $session->getCorrectCount();
        $cards = $session->getCardCount();

        return Response::structured([
            'status' => $status,
            'session' => [
                'uuid' => $session->getUuid()->value(),
                'list' => ['uuid' => $catalogue->getUid()->value(), 'title' => $title],
                'cards' => $cards,
                'correct' => $correct,
                'completed_at' => $session->getCompletedAt()?->format(DATE_ATOM) ?? $session->getStartedAt()->format(DATE_ATOM),
            ],
            'message' => $recorded->alreadySaved
                ? "This quiz on {$title} was already saved ({$correct} of {$cards} right); nothing changed."
                : "Saved the quiz on {$title}: {$correct} of {$cards} right.",
        ]);
    }

    /**
     * None of the service's own messages is passed on: they name integer item ids.
     */
    private function failureOf(Result $failure): Response
    {
        $error = $failure->getError();

        if ($error->status === HttpStatus::NOT_FOUND || $error->status === HttpStatus::FORBIDDEN) {
            return Response::error(self::NOT_FOUND_MESSAGE);
        }

        return match ($error->code) {
            'Study.ClientKeyReused' => Response::error('That key was already used to save a different quiz. Use a new key for a new quiz, or send the same answers again to get the first result back.'),
            'Study.CatalogueTypeNotSupported' => Response::error('Only quizzes on lists of kanji, words or radicals can be saved.'),
            'Study.ItemNotInCatalogue' => Response::error('The list changed while the quiz was being saved: an answer is for an item that is no longer on it. Nothing was saved.'),
            default => Response::error(self::TRY_LATER),
        };
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function questionRuleErrors(FlashcardField $prompt, FlashcardField $answer, AnswerMode $mode): array
    {
        $errors = [];

        if (! FlashcardQuestion::fieldsDiffer($prompt, $answer)) {
            $errors['answer'][] = 'must differ from prompt: a card cannot ask for what it shows.';
        }

        if (! FlashcardQuestion::modeFitsAnswer($mode, $answer)) {
            $errors['mode'][] = 'a character answer cannot be typed. Use mode options, or ask for the meaning or a reading instead.';
        }

        return $errors;
    }

    /**
     * @return array<int, string>
     */
    private function fieldNames(): array
    {
        return array_column(FlashcardField::cases(), 'value');
    }

    /**
     * @return array<int, string>
     */
    private function modeNames(): array
    {
        return [AnswerMode::TYPED->value, AnswerMode::OPTIONS->value];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(): array
    {
        return [
            'deck' => ['bail', 'required', 'string', 'uuid'],
            'key' => ['bail', 'required', 'string', 'regex:'.self::KEY_PATTERN],
            'answers' => ['bail', 'required', 'array', 'min:1', 'max:'.FinishedSessionDTO::MAX_ANSWERS],
            'answers.*' => ['bail', 'array'],
            'answers.*.item' => ['bail', 'required', 'string', 'uuid'],
            'answers.*.correct' => ['required', 'boolean'],
            'answers.*.given_answer' => ['nullable', 'string', 'max:500'],
            'answers.*.accepted_answers' => ['required', 'array', 'min:1', 'max:20'],
            'answers.*.accepted_answers.*' => ['string', 'max:500'],
            'answers.*.response_ms' => ['nullable', 'integer', 'between:0,'.self::MAX_RESPONSE_MS],
            'prompt' => ['nullable', 'string', Rule::in($this->fieldNames())],
            'answer' => ['nullable', 'string', Rule::in($this->fieldNames())],
            'mode' => ['nullable', 'string', Rule::in($this->modeNames())],
        ];
    }

    /**
     * @return array<string, string>
     */
    private function messages(): array
    {
        $deck = 'must be the uuid of the quizzed list, as get_flashcards returns it.';
        $key = 'must be 8 to 64 letters, digits, dots, dashes, underscores or colons, the same for every repeat of one quiz.';
        $answers = 'must have 1 to '.FinishedSessionDTO::MAX_ANSWERS.' entries, one per card asked.';
        $item = 'each answer needs item, the uuid of its card, from get_flashcards.';
        $field = 'must be one of '.implode(', ', $this->fieldNames()).'.';

        return [
            'deck.required' => $deck,
            'deck.string' => $deck,
            'deck.uuid' => $deck,
            'key.required' => $key,
            'key.string' => $key,
            'key.regex' => $key,
            'answers.required' => $answers,
            'answers.array' => $answers,
            'answers.min' => $answers,
            'answers.max' => $answers,
            'answers.*.array' => 'each answer must be an object with item, correct and accepted_answers.',
            'answers.*.item.required' => $item,
            'answers.*.item.string' => $item,
            'answers.*.item.uuid' => $item,
            'answers.*.correct.required' => 'each answer needs correct: true or false.',
            'answers.*.correct.boolean' => 'each answer needs correct: true or false.',
            'answers.*.given_answer.string' => 'given_answer must be text, or null.',
            'answers.*.given_answer.max' => 'given_answer must be at most 500 characters.',
            'answers.*.accepted_answers.required' => "each answer needs accepted_answers, the card's accepted_answers.",
            'answers.*.accepted_answers.array' => "each answer needs accepted_answers, the card's accepted_answers.",
            'answers.*.accepted_answers.min' => "each answer needs accepted_answers, the card's accepted_answers.",
            'answers.*.accepted_answers.max' => 'accepted_answers has at most 20 entries.',
            'answers.*.accepted_answers.*.string' => 'accepted_answers must be a list of text.',
            'answers.*.accepted_answers.*.max' => 'each accepted answer must be at most 500 characters.',
            'answers.*.response_ms.integer' => 'response_ms must be a whole number of milliseconds, or null.',
            'answers.*.response_ms.between' => 'response_ms must be from 0 to '.self::MAX_RESPONSE_MS.'.',
            'prompt.string' => $field,
            'prompt.in' => $field,
            'answer.string' => $field,
            'answer.in' => $field,
            'mode.string' => 'must be typed or options.',
            'mode.in' => 'must be typed or options.',
        ];
    }
}
