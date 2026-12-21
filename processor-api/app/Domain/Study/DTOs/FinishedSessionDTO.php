<?php

declare(strict_types=1);

namespace App\Domain\Study\DTOs;

use App\Domain\Shared\ValueObjects\EntityId;
use App\Domain\Study\ValueObjects\FlashcardQuestion;
use InvalidArgumentException;

/**
 * A quiz that is already over, to be saved in one piece: the list, the question every card asked,
 * one answer per card and the key the caller made up so a repeated call saves it once.
 */
final readonly class FinishedSessionDTO
{
    public const MAX_ANSWERS = 30;

    /**
     * @param list<StudyAttemptDTO> $attempts one per card, each item at most once
     */
    public function __construct(
        public EntityId $catalogueUuid,
        public FlashcardQuestion $question,
        public string $key,
        public array $attempts,
    ) {
        if ($attempts === [] || count($attempts) > self::MAX_ANSWERS) {
            throw new InvalidArgumentException('A finished session has 1 to '.self::MAX_ANSWERS.' answers');
        }

        if (count(array_unique(array_map(fn (StudyAttemptDTO $attempt): int => $attempt->itemId, $attempts))) !== count($attempts)) {
            throw new InvalidArgumentException('Each item can be answered once in a finished session');
        }
    }

    public function correctCount(): int
    {
        return count(array_filter($this->attempts, fn (StudyAttemptDTO $attempt): bool => $attempt->isCorrect));
    }

    /**
     * A hash of everything that is saved, whatever order the answers came in. The same key with the
     * same fingerprint is a repeat; the same key with another one is a different quiz.
     */
    public function fingerprint(): string
    {
        $attempts = array_map(fn (StudyAttemptDTO $attempt): array => [
            $attempt->itemId, $attempt->attemptNo, $attempt->givenAnswer, $attempt->expectedAnswers, $attempt->isCorrect, $attempt->responseMs,
        ], $this->attempts);
        usort($attempts, fn (array $a, array $b): int => $a[0] <=> $b[0]);

        return hash('sha256', json_encode([
            $this->catalogueUuid->value(),
            $this->question->prompt->value,
            $this->question->answer->value,
            $this->question->mode->value,
            $this->question->script->value,
            $attempts,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
