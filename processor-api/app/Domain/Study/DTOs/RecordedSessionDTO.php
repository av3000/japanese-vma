<?php

declare(strict_types=1);

namespace App\Domain\Study\DTOs;

use App\Domain\Study\Models\StudySession;

/**
 * The outcome of saving a finished session: the session, and whether this call wrote it or an
 * earlier call with the same key had.
 */
final readonly class RecordedSessionDTO
{
    public function __construct(
        public StudySession $session,
        public bool $alreadySaved,
    ) {
    }
}
