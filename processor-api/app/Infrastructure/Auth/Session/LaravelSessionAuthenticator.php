<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Session;

use App\Application\Auth\Interfaces\Providers\SessionAuthenticatorInterface;
use App\Domain\Shared\ValueObjects\UserId;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

final class LaravelSessionAuthenticator implements SessionAuthenticatorInterface
{
    public function __construct(private readonly Request $request)
    {
    }

    public function hasSession(): bool
    {
        return $this->request->hasSession();
    }

    public function signIn(UserId $userId): void
    {
        Auth::guard('web')->loginUsingId($userId->value());

        $this->request->session()->regenerate();
    }

    public function signOut(): void
    {
        Auth::guard('web')->logout();

        $this->request->session()->invalidate();
        $this->request->session()->regenerateToken();
    }
}
