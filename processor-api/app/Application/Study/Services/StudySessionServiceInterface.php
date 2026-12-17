<?php

declare(strict_types=1);

namespace App\Application\Study\Services;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Domain\Study\DTOs\FinishedSessionDTO;
use App\Domain\Study\DTOs\StudyAttemptDTO;
use App\Domain\Study\DTOs\StudySessionCreateDTO;
use App\Domain\Study\Models\StudySession;
use App\Shared\Results\Result;

interface StudySessionServiceInterface
{
    /**
     * Failures: Catalogues.NotFound, Catalogues.AccessDenied, Study.CatalogueTypeNotSupported,
     * Study.InvalidFieldCombination, Study.SessionCreationFailed.
     *
     * @return Result Success data: StudySession.
     */
    public function createSession(StudySessionCreateDTO $dto, AuthenticatedUser $user): Result;

    /**
     * A session that is not the caller's answers Study.SessionNotFound, never 403: the
     * endpoint must not confirm that someone else's session uuid exists. A first-pass
     * attempt (attempt_no 1) on a completed session is Study.SessionCompleted; retry rounds
     * (attempt_no 2 and up) are accepted after completion.
     *
     * @return Result Success data: bool, true when a row was written, false when the attempt already existed.
     */
    public function recordAttempt(EntityId $sessionUuid, StudyAttemptDTO $attempt, AuthenticatedUser $user): Result;

    /**
     * Idempotent: completing a completed session returns it unchanged.
     *
     * @return Result Success data: StudySession.
     */
    public function completeSession(EntityId $sessionUuid, int $correctCount, AuthenticatedUser $user): Result;

    /**
     * Saves a quiz that is already over, whole or not at all: the completed session and one
     * attempt per answer. The key makes the call safe to repeat: the same key with the same
     * content returns the first session (`alreadySaved`), the same key with other content is
     * Study.ClientKeyReused, and each learner has their own keys.
     *
     * Failures: Catalogues.NotFound, Catalogues.AccessDenied, Study.CatalogueTypeNotSupported,
     * Study.InvalidFieldCombination, Study.ItemNotInCatalogue, Study.ClientKeyReused,
     * Study.SessionCreationFailed.
     *
     * @return Result Success data: RecordedSessionDTO.
     */
    public function recordFinishedSession(FinishedSessionDTO $dto, AuthenticatedUser $user): Result;
}
