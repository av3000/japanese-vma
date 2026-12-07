<?php

namespace App\Providers;

use App\Application\Auth\Interfaces\Providers\ActorPermissionCheckerInterface;
use App\Application\Auth\Interfaces\Providers\CurrentUserProviderInterface;
use App\Application\Auth\Interfaces\Providers\SessionAuthenticatorInterface;
use App\Infrastructure\Auth\Passport\ApiTokenGuard;
use App\Infrastructure\Auth\Passport\LookupMemoisingTokenRepository;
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
use App\Infrastructure\Persistence\Models\TranslationLocale;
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
use App\Policies\TranslationLocaleAdminPolicy;
use App\Policies\UserPolicy;
use Illuminate\Auth\AuthManager;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\PassportUserProvider;
use Laravel\Passport\TokenRepository;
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
        TranslationLocale::class => TranslationLocaleAdminPolicy::class,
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

        // Passport registers its own `passport` guard when the auth manager resolves. Registering
        // ours from boot() runs after it, so the `api` guard resolves to the lighter ApiTokenGuard.
        Auth::resolved(function (AuthManager $auth): void {
            $auth->extend('passport', function ($app, string $name, array $config): ApiTokenGuard {
                return tap(new ApiTokenGuard(
                    $app->make(ResourceServer::class),
                    new PassportUserProvider(Auth::createUserProvider($config['provider']), $config['provider']),
                    $app->make(TokenRepository::class),
                    $app->make(ClientRepository::class),
                    $app->make('encrypter'),
                    $app->make('request'),
                ), function (ApiTokenGuard $guard) use ($app): void {
                    $app->refresh('request', $guard, 'setRequest');
                });
            });
        });
    }

    public function register()
    {
        $this->app->singleton(TokenRepository::class, LookupMemoisingTokenRepository::class);

        $this->app->bind(
            CurrentUserProviderInterface::class,
            PassportCurrentUserProvider::class,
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
