<?php

declare(strict_types=1);

namespace App\Domain\Auth\Errors;

use App\Shared\Enums\HttpStatus;
use App\Shared\Results\ResultError;

class AssistantErrors
{
    /**
     * One 404 for a connection that does not exist and for one that belongs to someone else, so a
     * learner cannot tell the two apart.
     */
    public static function notFound(): ResultError
    {
        return new ResultError(
            code: 'Assistants.NotFound',
            status: HttpStatus::NOT_FOUND,
            description: 'Connected assistant not found',
            detail: 'The requested assistant is not connected to your account'
        );
    }
}
