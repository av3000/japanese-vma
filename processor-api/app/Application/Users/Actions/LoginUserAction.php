<?php

declare(strict_types=1);

namespace App\Application\Users\Actions;

use App\Application\Auth\Interfaces\Providers\SessionAuthenticatorInterface;
use App\Application\Users\Interfaces\Repositories\UserRepositoryInterface;
use App\Domain\Users\DTOs\LoginUserDTO;
use App\Domain\Users\DTOs\RegisteredUserDTO;
use App\Domain\Users\Errors\UserErrors;
use App\Shared\Results\Result;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

final class LoginUserAction
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly SessionAuthenticatorInterface $sessionAuthenticator,
    ) {
    }

    /**
     * Authenticate the user and sign them in to the browser session
     *
     * @param LoginUserDTO $dto Login credentials
     *
     * @return Result Success data: RegisteredUserDTO, Failure data: ResultError
     */
    public function execute(LoginUserDTO $dto): Result
    {
        if (! $this->sessionAuthenticator->hasSession()) {
            return Result::failure(UserErrors::sessionUnavailable());
        }

        try {
            $authData = $this->userRepository->findByEmailForAuth($dto->email);

            if (! $authData) {
                return Result::failure(UserErrors::invalidCredentials());
            }

            if (! Hash::check($dto->password, $authData['passwordHash'])) {
                return Result::failure(UserErrors::invalidCredentials());
            }

            $domainUser = $authData['user'];

            $this->sessionAuthenticator->signIn($domainUser->getId());

            return Result::success(new RegisteredUserDTO(user: $domainUser));
        } catch (\Exception $e) {
            Log::error('User login failed', [
                'email' => $dto->email,
                'error' => $e->getMessage(),
            ]);

            return Result::failure(UserErrors::loginFailed());
        }
    }
}
