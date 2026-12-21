<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Domain\Shared\Enums\ArticleStatus;
use App\Domain\Shared\Enums\PublicityStatus;
use App\Domain\Shared\Enums\UserRole;
use App\Infrastructure\Auth\Passport\ApiTokenGuard;
use App\Infrastructure\Auth\Providers\PassportCurrentUserProvider;
use App\Infrastructure\Persistence\Models\Article;
use App\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Client;
use Laravel\Passport\Token;
use Tests\Support\CreatesPersonalAccessClient;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * PERF-12: a signed-in request resolves the user in at most two queries (the access token and the
 * user), the client and the admin flag come from the cache, and revocation still bites on the very
 * next request.
 *
 * These tests use real personal access tokens, not `Passport::actingAs()`, because the queries
 * under test run inside Passport's bearer-token guard, which `actingAs()` bypasses.
 */
final class ApiAuthQueryBudgetTest extends TestCase
{
    use CreatesPersonalAccessClient;
    use RefreshDatabase;
    use SeedsBaselineData;

    private const ARTICLES_URL = '/api/v1/articles?per_page=4&include_facets=false';

    /** The tables the authentication step reads from, whichever the guard or the provider uses. */
    private const AUTH_TABLES = ['oauth_access_tokens', 'oauth_clients', 'users', 'roles', 'model_has_roles'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->createPersonalAccessClient();
    }

    public function test_a_warm_signed_in_request_runs_at_most_two_auth_queries(): void
    {
        $token = $this->tokenFor($this->createUser());

        $this->signedInRequest($token, self::ARTICLES_URL)->assertOk();

        $authQueries = $this->authQueriesDuring(
            fn () => $this->signedInRequest($token, self::ARTICLES_URL)->assertOk(),
        );

        self::assertCount(2, $authQueries, "Expected the token and the user only, got:\n".implode("\n", $authQueries));
        self::assertStringContainsString('oauth_access_tokens', $authQueries[0]);
        self::assertStringContainsString('"users"', $authQueries[1]);
    }

    public function test_a_cold_signed_in_request_pays_for_the_client_and_roles_once(): void
    {
        $token = $this->tokenFor($this->createUser());

        $authQueries = $this->authQueriesDuring(
            fn () => $this->signedInRequest($token, self::ARTICLES_URL)->assertOk(),
        );

        self::assertCount(4, $authQueries, "Expected token, client, user and roles, got:\n".implode("\n", $authQueries));
    }

    public function test_a_revoked_token_is_rejected_on_the_very_next_request(): void
    {
        $user = $this->createUser();
        $result = $user->createToken('revocable');

        $this->signedInRequest($result->accessToken, '/api/v1/me')->assertOk();

        Token::query()->whereKey($result->token->id)->update(['revoked' => true]);

        $this->signedInRequest($result->accessToken, '/api/v1/me')->assertUnauthorized();
    }

    public function test_a_token_of_a_revoked_client_is_rejected_once_the_client_cache_expires(): void
    {
        $user = $this->createUser();
        $result = $user->createToken('client-revocation');

        $this->signedInRequest($result->accessToken, '/api/v1/me')->assertOk();

        Client::query()->whereKey($result->token->client_id)->update(['revoked' => true]);

        $this->travel(ApiTokenGuard::CLIENT_CACHE_SECONDS + 1)->seconds();

        $this->signedInRequest($result->accessToken, '/api/v1/me')->assertUnauthorized();
    }

    public function test_removing_the_admin_role_takes_effect_on_the_very_next_request(): void
    {
        $admin = $this->createUser();
        $admin->assignRole(UserRole::ADMIN->value);
        $privateArticle = $this->createPrivateArticleOfSomeoneElse();
        $token = $this->tokenFor($admin);

        $this->assertListedFor($token, $privateArticle, true);

        $admin->removeRole(UserRole::ADMIN->value);

        $this->assertListedFor($token, $privateArticle, false);
    }

    public function test_granting_the_admin_role_takes_effect_on_the_very_next_request(): void
    {
        $user = $this->createUser();
        $privateArticle = $this->createPrivateArticleOfSomeoneElse();
        $token = $this->tokenFor($user);

        $this->assertListedFor($token, $privateArticle, false);

        $user->assignRole(UserRole::ADMIN->value);

        $this->assertListedFor($token, $privateArticle, true);
    }

    public function test_a_role_change_that_bypasses_the_application_takes_effect_once_the_cache_expires(): void
    {
        $admin = $this->createUser();
        $admin->assignRole(UserRole::ADMIN->value);
        $privateArticle = $this->createPrivateArticleOfSomeoneElse();
        $token = $this->tokenFor($admin);

        $this->assertListedFor($token, $privateArticle, true);

        DB::table('model_has_roles')->where('model_id', $admin->id)->delete();

        $this->assertListedFor($token, $privateArticle, true);

        $this->travel(PassportCurrentUserProvider::ADMIN_FLAG_CACHE_SECONDS + 1)->seconds();

        $this->assertListedFor($token, $privateArticle, false);
    }

    private function createPrivateArticleOfSomeoneElse(): Article
    {
        return Article::factory()->byUser($this->createUser())->create([
            'publicity' => PublicityStatus::PRIVATE,
            'status' => ArticleStatus::PENDING,
        ]);
    }

    private function assertListedFor(string $token, Article $article, bool $expected): void
    {
        $uuids = $this->signedInRequest($token, self::ARTICLES_URL)->assertOk()->json('items.*.uuid');

        self::assertSame($expected, in_array((string) $article->uuid, $uuids, true));
    }

    /**
     * One signed-in GET that behaves like a fresh request. Inside one test the guard keeps the user
     * it resolved, every route keeps its controller, whose current-user provider keeps the
     * principal too, and Passport remembers each client row it read through `once()`. Production
     * never sees any of these because each request is a fresh container, so all are dropped first.
     */
    private function signedInRequest(string $token, string $url): TestResponse
    {
        $this->app->make('auth')->forgetGuards();
        Once::flush();

        foreach ($this->app->make('router')->getRoutes() as $route) {
            $route->flushController();
        }

        return $this->withToken($token)->getJson($url);
    }

    private function createUser(): User
    {
        return User::factory()->create();
    }

    private function tokenFor(User $user): string
    {
        return $user->createToken('perf-12')->accessToken;
    }

    /**
     * @return list<string> the SQL of every authentication query the callback ran, in order
     */
    private function authQueriesDuring(callable $callback): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();

        $callback();

        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        return array_values(array_filter(
            $queries,
            static function (string $sql): bool {
                foreach (self::AUTH_TABLES as $table) {
                    if (preg_match('/from "'.$table.'"|join "'.$table.'"/', $sql) === 1) {
                        return true;
                    }
                }

                return false;
            },
        ));
    }

    protected function tearDown(): void
    {
        Cache::flush();

        parent::tearDown();
    }
}
