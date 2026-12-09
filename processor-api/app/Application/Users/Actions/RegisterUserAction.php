<?php

declare(strict_types=1);

namespace App\Application\Users\Actions;

use App\Application\Auth\Interfaces\Providers\SessionAuthenticatorInterface;
use App\Application\Catalogues\Interfaces\Repositories\CatalogueRepositoryInterface;
use App\Application\Users\Interfaces\Repositories\UserRepositoryInterface;
use App\Domain\Users\DTOs\RegisteredUserDTO;
use App\Domain\Users\DTOs\RegisterUserDTO;
use App\Domain\Users\Errors\UserErrors;
use App\Domain\Users\Factories\UserFactory;
use App\Shared\Results\Result;
use Illuminate\Support\Facades\DB;

final class RegisterUserAction
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly CatalogueRepositoryInterface $catalogueRepository,
        private readonly SessionAuthenticatorInterface $sessionAuthenticator,
    ) {
    }

    /**
     * Register a new user with default setup and sign them in to the browser session
     *
     * @param RegisterUserDTO $dto Registration data
     *
     * @return Result Success data: RegisteredUserDTO, Failure data: ResultError
     */
    public function execute(RegisterUserDTO $dto): Result
    {
        if (! $this->sessionAuthenticator->hasSession()) {
            return Result::failure(UserErrors::sessionUnavailable());
        }

        $registered = DB::transaction(function () use ($dto) {
            $userData = UserFactory::createFromDTO($dto);

            $result = $this->userRepository->create(
                uuid: $userData['uuid'],
                name: $userData['name'],
                email: $userData['email'],
                hashedPassword: $userData['hashedPassword']
            );

            $this->catalogueRepository->createDefaultCataloguesForUser($result['userId']);

            $domainUser = $this->userRepository->findByUuid($result['uuid']);

            if (! $domainUser) {
                return Result::failure(UserErrors::notFound($result['uuid']->value()));
            }

            return new RegisteredUserDTO(user: $domainUser);
        });

        if ($registered instanceof Result) {
            return $registered;
        }

        $this->sessionAuthenticator->signIn($registered->user->getId());

        return Result::success($registered);
    }
}
