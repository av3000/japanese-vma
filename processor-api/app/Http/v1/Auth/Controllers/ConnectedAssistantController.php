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
     * `connect_url` is the address of the signed-in MCP server, to paste into an assistant's settings; it is
     * null where that server is switched off.
     *
     * @response array{success: true, data: ConnectedAssistantResource[], connect_url: string|null}
     */
    #[Response(type: 'array{success: true, data: ConnectedAssistantResource[], connect_url: string|null}')]
    public function index(): JsonResponse
    {
        $result = $this->connectedAssistants->listFor($this->requiredAuthenticatedUser());

        if ($result->isFailure()) {
            return TypedResults::fromError($result->getError());
        }

        return response()->json([
            'success' => true,
            'data' => ConnectedAssistantResource::collection($result->getData()),
            'connect_url' => $this->connectUrl(),
        ]);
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

    /**
     * The backend's own address, not the request's: behind the website's proxy the request's host is
     * the proxy's, and the assistant connects straight to the backend.
     */
    private function connectUrl(): ?string
    {
        if (! config('study_mcp.enabled')) {
            return null;
        }

        return rtrim((string) config('app.url'), '/').'/mcp/my-study';
    }

    private function requiredAuthenticatedUser(): AuthenticatedUser
    {
        return $this->currentUserProvider->currentAuthenticatedUser()
            ?? throw new AuthenticationException;
    }
}
