<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Repositories;

use App\Application\Study\Interfaces\Repositories\StudySessionRepositoryInterface;
use App\Domain\Shared\Enums\ObjectTemplateType;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Domain\Study\DTOs\StoredFinishedSession;
use App\Domain\Study\DTOs\StudyAttemptDTO;
use App\Domain\Study\Models\StudySession as DomainStudySession;
use App\Infrastructure\Persistence\Models\StudyAttempt;
use App\Infrastructure\Persistence\Models\StudySession as PersistenceStudySession;
use Illuminate\Support\Facades\DB;

final class StudySessionRepository implements StudySessionRepositoryInterface
{
    public function __construct(
        private readonly StudySessionMapper $mapper,
    ) {
    }

    public function create(DomainStudySession $session): DomainStudySession
    {
        $entity = PersistenceStudySession::create($this->mapper->mapToEntity($session));
        $entity->load('catalogue');

        return $this->mapper->mapToDomain($entity);
    }

    public function findByUuid(EntityId $uuid): ?DomainStudySession
    {
        $entity = PersistenceStudySession::query()
            ->with('catalogue')
            ->where('uuid', $uuid->value())
            ->first();

        return $entity ? $this->mapper->mapToDomain($entity) : null;
    }

    public function recordAttempt(int $sessionId, ObjectTemplateType $itemType, StudyAttemptDTO $attempt): bool
    {
        // One statement: the unique (session, item, attempt_no) constraint is the duplicate
        // check and `ON CONFLICT DO NOTHING` reports a retried request as zero rows. Catching
        // a unique-violation exception is not an option here: PostgreSQL aborts the whole
        // transaction on any failed statement, so a caller's (or the test suite's) transaction
        // would be left unusable. `insertOrIgnore` bypasses the model casts, hence the JSON.
        $inserted = StudyAttempt::query()->insertOrIgnore([
            'session_id' => $sessionId,
            'item_id' => $attempt->itemId,
            'entity_type_uuid' => $itemType->value,
            'attempt_no' => $attempt->attemptNo,
            'given_answer' => $attempt->givenAnswer,
            'expected_answers' => json_encode($attempt->expectedAnswers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'is_correct' => $attempt->isCorrect,
            'response_ms' => $attempt->responseMs,
            'answered_at' => now(),
        ]);

        return $inserted === 1;
    }

    public function complete(int $sessionId, int $correctCount): DomainStudySession
    {
        $entity = PersistenceStudySession::query()->with('catalogue')->findOrFail($sessionId);
        $entity->correct_count = $correctCount;
        $entity->completed_at = now()->toImmutable();
        $entity->save();

        return $this->mapper->mapToDomain($entity);
    }

    public function findByClientKey(int $userId, string $key): ?StoredFinishedSession
    {
        $entity = PersistenceStudySession::query()
            ->with('catalogue')
            ->where('user_id', $userId)
            ->where('client_key', $key)
            ->first();

        return $entity === null
            ? null
            : new StoredFinishedSession($this->mapper->mapToDomain($entity), $entity->client_fingerprint);
    }

    /**
     * The attempts are plain inserts (they bypass the model casts, hence the JSON): the session is new, so none can clash.
     */
    public function saveFinished(DomainStudySession $session, ObjectTemplateType $itemType, array $attempts, string $key, string $fingerprint): ?DomainStudySession
    {
        return DB::transaction(function () use ($session, $itemType, $attempts, $key, $fingerprint): ?DomainStudySession {
            $now = now();

            $inserted = PersistenceStudySession::query()->insertOrIgnore([
                ...$this->mapper->mapToEntity($session),
                'client_key' => $key,
                'client_fingerprint' => $fingerprint,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($inserted === 0) {
                return null;
            }

            $entity = PersistenceStudySession::query()->with('catalogue')->where('uuid', $session->getUuid()->value())->firstOrFail();

            StudyAttempt::query()->insert(array_map(fn (StudyAttemptDTO $attempt): array => [
                'session_id' => $entity->id,
                'item_id' => $attempt->itemId,
                'entity_type_uuid' => $itemType->value,
                'attempt_no' => $attempt->attemptNo,
                'given_answer' => $attempt->givenAnswer,
                'expected_answers' => json_encode($attempt->expectedAnswers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'is_correct' => $attempt->isCorrect,
                'response_ms' => $attempt->responseMs,
                'answered_at' => $now,
            ], $attempts));

            return $this->mapper->mapToDomain($entity);
        });
    }
}
