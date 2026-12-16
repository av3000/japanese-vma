<?php

declare(strict_types=1);

namespace App\Domain\Auth\DTOs;

use App\Domain\Shared\ValueObjects\EntityId;
use DateTimeImmutable;

/**
 * An assistant a learner approved, as the learner sees it.
 *
 * The assistant chose `name` and `redirectUri` itself when it registered, so both are text to
 * show, never anything to trust.
 */
final readonly class ConnectedAssistant
{
    public function __construct(
        public EntityId $uuid,
        public string $name,
        public string $redirectUri,
        public DateTimeImmutable $connectedAt,
        public DateTimeImmutable $lastRenewedAt,
    ) {
    }
}
