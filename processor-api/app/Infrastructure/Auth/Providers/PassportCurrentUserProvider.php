<?php

declare(strict_types=1);

namespace App\Infrastructure\Auth\Providers;

use App\Application\Auth\DTOs\AuthenticatedUser;
use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Domain\Shared\Enums\UserRole;
use App\Domain\Shared\ValueObjects\EntityId;
use App\Domain\Shared\ValueObjects\UserId;
use App\Domain\Shared\ValueObjects\UserName;
use App\Domain\Users\Models\User as DomainUser;
use App\Infrastructure\Persistence\Models\User as PersistenceUser;
use App\Infrastructure\Persistence\Repositories\UserMapper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Passport\AccessToken;
use LogicException;

final class PassportCurrentUserProvider implements CurrentUserProviderInterface
{
    /**
     * How long a user's admin flag is served from the cache. Role changes made through Spatie
     * invalidate it at once (InvalidateCachedAdminFlag); this lifetime only bounds a change written
     * straight to the database, such as a manual SQL fix.
     */
    public const ADMIN_FLAG_CACHE_SECONDS = 1800;

    private const ADMIN_FLAG_CACHE_KEY_PREFIX = 'auth.is-admin.';

    /** The guard that signs in the AI assistants of the signed-in MCP server. */
    public const ASSISTANT_GUARD = 'mcp';

    /** Routes of the signed-in MCP servers are named `mcp.<server>`; the one named here is MyStudyServer's. */
    public const ASSISTANT_ROUTES = 'mcp.*';

    private bool $principalResolved = false;

    private ?PersistenceUser $principal = null;

    private bool $authenticatedUserResolved = false;

    private ?AuthenticatedUser $authenticatedUser = null;

    private bool $userResolved = false;

    private ?DomainUser $user = null;

    public function __construct(
        private readonly Request $request,
        private readonly UserMapper $userMapper,
    ) {
    }

    public function currentAuthenticatedUser(): ?AuthenticatedUser
    {
        if ($this->authenticatedUserResolved) {
            return $this->authenticatedUser;
        }

        $this->authenticatedUserResolved = true;
        $user = $this->currentPrincipal();

        if ($user === null) {
            return null;
        }

        return $this->authenticatedUser = $this->isAssistantRequest()
            ? self::assistantFor($user)
            : self::authenticatedUserFor($user);
    }

    /**
     * The same learner as an assistant acts for them: never an admin, whatever roles they hold. An
     * assistant works from a conversation nobody on the site sees, so staff powers stay on the
     * website, and every policy behind the services treats the learner as an ordinary one.
     */
    public static function assistantFor(PersistenceUser $user): AuthenticatedUser
    {
        return new AuthenticatedUser(
            id: new UserId((int) $user->id),
            uuid: new EntityId((string) $user->uuid),
            name: new UserName((string) $user->name),
            isAdmin: false,
        );
    }

    /**
     * Map a persistence principal to the application-level user. Public so places that
     * receive the principal from the framework directly (broadcast channel classes) share
     * the one mapping.
     */
    public static function authenticatedUserFor(PersistenceUser $user): AuthenticatedUser
    {
        return new AuthenticatedUser(
            id: new UserId((int) $user->id),
            uuid: new EntityId((string) $user->uuid),
            name: new UserName((string) $user->name),
            isAdmin: self::isAdmin($user),
        );
    }

    /**
     * Drop a user's cached admin flag, so their next request reads their roles afresh.
     */
    public static function invalidateAdminFlag(int|string $userId): void
    {
        Cache::forget(self::ADMIN_FLAG_CACHE_KEY_PREFIX.$userId);
    }

    public function currentUser(): ?DomainUser
    {
        if ($this->userResolved) {
            return $this->user;
        }

        $this->userResolved = true;
        $user = $this->currentPrincipal();

        return $this->user = $user === null
            ? null
            : $this->userMapper->mapToDomain($user);
    }

    public function currentAccessTokenId(): ?string
    {
        $token = $this->currentPrincipal()?->token();

        if (! $token instanceof AccessToken) {
            return null;
        }

        $tokenId = $token->oauth_access_token_id;

        return $tokenId === null ? null : (string) $tokenId;
    }

    private function currentPrincipal(): ?PersistenceUser
    {
        if ($this->principalResolved) {
            return $this->principal;
        }

        $this->principalResolved = true;

        // On a signed-in MCP route only the `mcp` guard counts. The others would each read the same
        // Bearer token again, and `api` refuses it anyway.
        $principal = $this->isAssistantRequest()
            ? $this->request->user(self::ASSISTANT_GUARD)
            : ($this->request->user('sanctum') ?? $this->request->user('api'));

        if ($principal !== null && ! $principal instanceof PersistenceUser) {
            throw new LogicException('The sanctum, api and mcp guards must resolve a persistence User.');
        }

        return $this->principal = $principal;
    }

    private function isAssistantRequest(): bool
    {
        return (bool) $this->request->routeIs(self::ASSISTANT_ROUTES);
    }

    private static function isAdmin(PersistenceUser $user): bool
    {
        if ($user->relationLoaded('roles')) {
            return $user->roles->contains(
                static fn ($role): bool => $role->name === UserRole::ADMIN->value,
            );
        }

        return Cache::remember(
            self::ADMIN_FLAG_CACHE_KEY_PREFIX.$user->getKey(),
            self::ADMIN_FLAG_CACHE_SECONDS,
            static fn (): bool => $user->hasRole(UserRole::ADMIN->value),
        );
    }
}
