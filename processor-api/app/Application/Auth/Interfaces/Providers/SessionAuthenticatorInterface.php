<?php

declare(strict_types=1);

namespace App\Application\Auth\Interfaces\Providers;

use App\Domain\Shared\ValueObjects\UserId;

interface SessionAuthenticatorInterface
{
    /**
     * Whether the current request carries a browser session that a sign-in can be stored in.
     */
    public function hasSession(): bool;

    /**
     * Store the user in a fresh session id so a session id from before the sign-in is useless.
     */
    public function signIn(UserId $userId): void;

    /**
     * Forget the user and discard the session and its CSRF token.
     */
    public function signOut(): void;
}
