<?php

namespace App\Providers;

use App\Application\Auth\Interfaces\Providers\ActorPermissionCheckerInterface;
use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Application\Auth\Interfaces\Providers\SessionAuthenticatorInterface;
use App\Application\Auth\Interfaces\Services\ConnectedAssistantServiceInterface;
use App\Infrastructure\Auth\Passport\ApiTokenGuard;
use App\Infrastructure\Auth\Passport\PassportConnectedAssistantService;
use App\Infrastructure\Auth\Providers\PassportCurrentUserProvider;
use App\Infrastructure\Auth\Providers\SpatieActorPermissionChecker;
use App\Infrastructure\Auth\Session\LaravelSessionAuthenticator;
use App\Infrastructure\Persistence\Models\AdminActivity;
use App\Infrastructure\Persistence\Models\Article;
use App\Infrastructure\Persistence\Models\Catalogue;
use App\Infrastructure\Persistence\Models\Comment;
use App\Infrastructure\Persistence\Models\Kanji;
use App\Infrastructure\Persistence\Models\Post;
use App\Infrastructure\Persistence\Models\ProcessingState;
use App\Infrastructure\Persistence\Models\Radical;
use App\Infrastructure\Persistence\Models\Sentence;
use App\Infrastructure\Persistence\Models\Uniquehashtag;
use App\Infrastructure\Persistence\Models\User;
use App\Infrastructure\Persistence\Models\Word;
use App\Policies\AdminActivityPolicy;
use App\Policies\ArticleAdminPolicy;
use App\Policies\CatalogueAdminPolicy;
use App\Policies\CommentAdminPolicy;
use App\Policies\HashtagAdminPolicy;
use App\Policies\PostAdminPolicy;
use App\Policies\ProcessingStateAdminPolicy;
use App\Policies\RolePolicy;
use App\Policies\StudyMaterialAdminPolicy;
use App\Policies\UserPolicy;
use DateInterval;
use Illuminate\Auth\AuthManager;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportUserProvider;
use Laravel\Sanctum\Sanctum;
use League\OAuth2\Server\ResourceServer;
use Spatie\Permission\Models\Role as SpatieRole;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array
     */
    protected $policies = [
        User::class => UserPolicy::class,
        SpatieRole::class => RolePolicy::class,
        AdminActivity::class => AdminActivityPolicy::class,
        Article::class => ArticleAdminPolicy::class,
        Post::class => PostAdminPolicy::class,
        Comment::class => CommentAdminPolicy::class,
        Uniquehashtag::class => HashtagAdminPolicy::class,
        Catalogue::class => CatalogueAdminPolicy::class,
        Kanji::class => StudyMaterialAdminPolicy::class,
        Radical::class => StudyMaterialAdminPolicy::class,
        Word::class => StudyMaterialAdminPolicy::class,
        Sentence::class => StudyMaterialAdminPolicy::class,
        ProcessingState::class => ProcessingStateAdminPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();

        // Sanctum only supplies the session guard here. Passport issues every Bearer token, so the
        // `sanctum` guard must never look a token up in its own `personal_access_tokens` table.
        Sanctum::getAccessTokenFromRequestUsing(static fn (): ?string => null);

        // Existing OAuth clients and tokens carry integer ids, and changing a client's id would
        // invalidate every token issued for it. Passport 13 defaults to UUIDs for new clients.
        Passport::$clientUuids = false;

        $this->configureAssistantTokens();

        // Passport registers its own `passport` guard when the auth manager resolves. Registering
        // ours from boot() runs after it, so the `api` and `mcp` guards resolve to the lighter ApiTokenGuard.
        Auth::resolved(function (AuthManager $auth): void {
            $auth->extend('passport', function ($app, string $name, array $config): ApiTokenGuard {
                $guard = new ApiTokenGuard(
                    $app->make(ResourceServer::class),
                    new PassportUserProvider(Auth::createUserProvider($config['provider']), $config['provider']),
                    $app->make(ClientRepository::class),
                    $app->make('encrypter'),
                    $app->make('request'),
                );

                if ($name === PassportCurrentUserProvider::ASSISTANT_GUARD) {
                    $guard->acceptAssistantsOnly();
                }

                return tap($guard, function (ApiTokenGuard $guard) use ($app): void {
                    $app->refresh('request', $guard, 'setRequest');
                });
            });
        });
    }

    /**
     * What an AI assistant is given when a learner allows it (MCP-LISTS-03): one scope, short-lived
     * access tokens, and refresh tokens that are replaced each time they are used. The "Allow"
     * page is our own Blade view, in the website's style and without a third-party font.
     */
    private function configureAssistantTokens(): void
    {
        // Set here so the package's own, vaguer description does not win. This is also what the
        // "Allow" page lists as what the assistant may do.
        Passport::tokensCan([
            ApiTokenGuard::ASSISTANT_SCOPE => 'Read your own study lists, private ones included, quiz you from them, save a finished quiz as a study session, and change your lists: add a kanji, word or radical to a list or remove one.',
        ]);

        Passport::tokensExpireIn(new DateInterval('PT1H'));
        Passport::refreshTokensExpireIn(new DateInterval('P30D'));

        Passport::authorizationView('mcp.authorize');
    }

    public function register()
    {
        // Assistants sign in with the authorization code grant only. Passport reads this flag when it
        // loads its routes in its own boot(), so it is set here, while providers register. With the
        // grant off, no `/oauth/device*` route exists and `passport:purge` skips `oauth_device_codes`,
        // a table this app has no migration for.
        Passport::$deviceCodeGrantEnabled = false;

        $this->app->bind(
            CurrentUserProviderInterface::class,
            PassportCurrentUserProvider::class,
        );

        $this->app->bind(
            ConnectedAssistantServiceInterface::class,
            PassportConnectedAssistantService::class,
        );

        $this->app->bind(
            SessionAuthenticatorInterface::class,
            LaravelSessionAuthenticator::class,
        );

        $this->app->bind(
            ActorPermissionCheckerInterface::class,
            SpatieActorPermissionChecker::class,
        );
    }
}
