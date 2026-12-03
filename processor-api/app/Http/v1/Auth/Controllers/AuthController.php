<?php

declare(strict_types=1);

namespace App\Http\v1\Auth\Controllers;

use App\Application\Users\Actions\GetCurrentUserAction;
use App\Application\Users\Actions\LoginUserAction;
use App\Application\Users\Actions\LogoutUserAction;
use App\Application\Users\Actions\RegisterUserAction;
use App\Domain\Users\DTOs\LoginUserDTO;
use App\Domain\Users\DTOs\RegisterUserDTO;
use App\Http\Controllers\Controller;
use App\Http\v1\Auth\Requests\LoginRequest;
use App\Http\v1\Auth\Requests\RegisterRequest;
use App\Http\v1\Auth\Resources\AuthUserResource;
use App\Shared\Http\TypedResults;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;

class AuthController extends Controller
{
    public function __construct(
        private readonly RegisterUserAction $registerUserAction,
        private readonly LoginUserAction $loginUserAction,
        private readonly GetCurrentUserAction $getCurrentUserAction,
        private readonly LogoutUserAction $logoutUserAction,
    ) {
    }

    /**
     * POST /api/v1/register
     * Register a new user and sign them in to the browser session
     *
     * @response array{success: true, data: AuthUserResource}
     */
    #[Response(201, type: 'array{success: true, data: AuthUserResource}')]
    public function register(RegisterRequest $request): JsonResponse
    {
        $dto = RegisterUserDTO::fromRequest($request->validated());

        $result = $this->registerUserAction->execute($dto);

        if ($result->isFailure()) {
            return TypedResults::fromError($result->getError());
        }

        $registeredUser = $result->getData();

        return TypedResults::created(
            new AuthUserResource($registeredUser->user)
        );
    }

    /**
     * POST /api/v1/login
     * Sign in with email and password; the session cookie set on the response is the credential
     *
     * @response array{success: true, data: AuthUserResource}
     */
    #[Response(type: 'array{success: true, data: AuthUserResource}')]
    public function login(LoginRequest $request): JsonResponse
    {
        $dto = LoginUserDTO::fromRequest($request->validated());

        $result = $this->loginUserAction->execute($dto);

        if ($result->isFailure()) {
            return TypedResults::fromError($result->getError());
        }

        $loggedInUser = $result->getData();

        return TypedResults::ok(
            new AuthUserResource($loggedInUser->user)
        );
    }

    /**
     * POST /api/v1/logout
     * Sign out of the browser session, or revoke the Bearer token that made the request
     *
     * @response array{success: true, message: string}
     */
    #[Response(type: 'array{success: true, message: string}')]
    public function logout(): JsonResponse
    {
        $result = $this->logoutUserAction->execute();

        if ($result->isFailure()) {
            return TypedResults::fromError($result->getError());
        }

        return TypedResults::ok(null, 'Successfully logged out');
    }

    /**
     * GET /api/v1/me
     *
     * @response array{success: true, data: AuthUserResource}
     */
    #[Response(type: 'array{success: true, data: AuthUserResource}')]
    public function me(): JsonResponse
    {
        $result = $this->getCurrentUserAction->execute();

        if ($result->isFailure()) {
            return TypedResults::fromError($result->getError());
        }

        return TypedResults::ok(
            new AuthUserResource($result->getData())
        );
    }
}
