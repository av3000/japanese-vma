<?php

declare(strict_types=1);

namespace App\Http\v1\Auth\Controllers;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Application\Auth\Interfaces\Services\ConnectedAssistantServiceInterface;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Http\Controllers\Controller;
use App\Http\v1\Auth\Resources\ConnectedAssistantResource;
use App\Http\v1\Shared\Resources\ProblemDetailsResource;
use App\Shared\Http\TypedResults;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;

class ConnectedAssistantController extends Controller
{
    public function __construct(
        private readonly ConnectedAssistantServiceInterface $connectedAssistants,
        private readonly CurrentUserProviderInterface $currentUserProvider,
    ) {
    }

    /**
     * GET /api/v1/me/assistants
     * The assistants the signed-in learner approved and that can still renew their access
     *
     * @response array{success: true, data: ConnectedAssistantResource[]}
     */
    #[Response(type: 'array{success: true, data: ConnectedAssistantResource[]}')]
    public function index(): JsonResponse
    {
        $result = $this->connectedAssistants->listFor($this->requiredAuthenticatedUser());

        if ($result->isFailure()) {
            return TypedResults::fromError($result->getError());
        }

        return TypedResults::ok(ConnectedAssistantResource::collection($result->getData()));
    }

    /**
     * DELETE /api/v1/me/assistants/{uuid}
     * Ends the signed-in learner's access for one assistant; another learner's connection answers 404
     */
    #[Response(204, description: 'The assistant can no longer use the learner\'s account')]
    #[Response(404, type: ProblemDetailsResource::class, description: 'No such assistant, or it belongs to another learner')]
    public function destroy(string $uuid): JsonResponse
    {
        $result = $this->connectedAssistants->remove(
            $this->requiredAuthenticatedUser(),
            EntityId::from($uuid),
        );

        if ($result->isFailure()) {
            return TypedResults::fromError($result->getError());
        }

        return TypedResults::noContent();
    }

    private function requiredAuthenticatedUser(): AuthenticatedUser
    {
        return $this->currentUserProvider->currentAuthenticatedUser()
            ?? throw new AuthenticationException;
    }
}
