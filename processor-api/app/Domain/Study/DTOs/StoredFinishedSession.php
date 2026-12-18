<?php

declare(strict_types=1);

namespace App\Domain\Study\DTOs;

use App\Domain\Study\Models\StudySession;

/**
 * A session saved under a key, with the fingerprint of what was saved (null when it was saved without one).
 */
final readonly class StoredFinishedSession
{
    public function __construct(
        public StudySession $session,
        public ?string $fingerprint,
    ) {
    }
}
