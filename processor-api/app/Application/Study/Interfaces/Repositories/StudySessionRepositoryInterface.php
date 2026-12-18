<?php

declare(strict_types=1);

namespace App\Application\Study\Interfaces\Repositories;

use App\Domain\Shared\Enums\ObjectTemplateType;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Domain\Study\DTOs\StoredFinishedSession;
use App\Domain\Study\DTOs\StudyAttemptDTO;
use App\Domain\Study\Models\StudySession;

interface StudySessionRepositoryInterface
{
    public function create(StudySession $session): StudySession;

    public function findByUuid(EntityId $uuid): ?StudySession;

    /**
     * Stores one answer. Returns false when the same `(session, item, attempt_no)` is
     * already recorded, so a retried request is a no-op rather than a second row.
     */
    public function recordAttempt(int $sessionId, ObjectTemplateType $itemType, StudyAttemptDTO $attempt): bool;

    public function complete(int $sessionId, int $correctCount): StudySession;

    /**
     * The session a learner saved under a key, with the fingerprint of what was saved.
     */
    public function findByClientKey(int $userId, string $key): ?StoredFinishedSession;

    /**
     * Stores a finished session and all its attempts in one transaction: all of it or none.
     * Returns null when the learner already has a session under the key (a call that lost a
     * race to the same key), and then writes nothing. This is one `ON CONFLICT DO NOTHING`
     * statement, not a caught unique violation: PostgreSQL aborts the whole transaction on a
     * failed statement, and the caller's transaction would be left unusable.
     *
     * @param list<StudyAttemptDTO> $attempts
     */
    public function saveFinished(StudySession $session, ObjectTemplateType $itemType, array $attempts, string $key, string $fingerprint): ?StudySession;
}
