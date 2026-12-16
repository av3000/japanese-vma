<?php

declare(strict_types=1);

namespace App\Application\Auth\Interfaces\Services;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Domain\Auth\DTOs\ConnectedAssistant;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Shared\Results\Result;

/**
 * The assistants one learner approved, and the way to end that approval.
 */
interface ConnectedAssistantServiceInterface
{
    /**
     * Assistants that can still renew their access, newest renewal first.
     *
     * @return Result<list<ConnectedAssistant>>
     */
    public function listFor(AuthenticatedUser $learner): Result;

    /**
     * Ends this learner's access and refresh tokens for the assistant, and codes they approved but
     * the assistant has not exchanged yet. The assistant itself stays registered, since other
     * learners may use it. Someone else's connection answers as a missing one.
     *
     * @return Result<null>
     */
    public function remove(AuthenticatedUser $learner, EntityId $connection): Result;
}
