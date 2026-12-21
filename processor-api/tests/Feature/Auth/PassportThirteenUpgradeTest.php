<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Infrastructure\Persistence\Models\User;
use DateInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Once;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Request;
use Tests\Support\CreatesPersonalAccessClient;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * What the move to Passport 13 must keep working, and what it adds.
 *
 * Production holds OAuth clients and tokens written by Passport 12, so the tests that matter most
 * put the `oauth_clients` table back into its old shape, store rows the old way and only then run
 * the migration.
 */
final class PassportThirteenUpgradeTest extends TestCase
{
    use CreatesPersonalAccessClient;
    use RefreshDatabase;
    use SeedsBaselineData;

    private const MIGRATION = 'database/migrations/2026_12_16_000000_add_passport_13_columns_to_oauth_clients_table.php';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
    }

    public function test_a_token_and_client_stored_by_passport_12_sign_in_after_the_migration(): void
    {
        $this->rollBackClientMigration();

        // The first user and the personal access client share an id, as they do on a fresh install.
        $user = User::factory()->create();
        $this->insertPassport12Client(['id' => $user->id, 'personal_access_client' => true, 'secret' => 'plain-secret']);
        $token = $user->createToken('stored-before-the-upgrade')->accessToken;

        $this->runClientMigration();

        $this->signedInRequest($token)->assertOk()->assertJsonPath('data.uuid', $user->uuid);
    }

    public function test_the_migration_gives_each_old_client_only_the_grants_it_had(): void
    {
        $this->rollBackClientMigration();

        $owner = User::factory()->create();
        $this->insertPassport12Client(['id' => 101, 'personal_access_client' => true, 'secret' => 'plain-secret']);
        $this->insertPassport12Client(['id' => 102, 'password_client' => true, 'secret' => 'plain-secret']);
        $this->insertPassport12Client(['id' => 103, 'redirect' => 'http://localhost/a,http://localhost/b', 'secret' => null]);
        $this->insertPassport12Client(['id' => 104, 'user_id' => $owner->id, 'secret' => 'plain-secret']);

        $this->runClientMigration();

        $clients = DB::table('oauth_clients')->whereIn('id', [101, 102, 103, 104])->get()->keyBy('id');

        self::assertSame(['personal_access'], json_decode($clients[101]->grant_types, true));
        self::assertSame(['password', 'refresh_token'], json_decode($clients[102]->grant_types, true));
        self::assertSame(['authorization_code', 'implicit', 'refresh_token'], json_decode($clients[103]->grant_types, true));
        self::assertSame(['http://localhost/a', 'http://localhost/b'], json_decode($clients[103]->redirect_uris, true));
        self::assertSame(['refresh_token'], json_decode($clients[104]->grant_types, true));
        self::assertSame($owner->id, (int) $clients[104]->owner_id);
        self::assertSame(User::class, $clients[104]->owner_type);
        self::assertNull($clients[101]->owner_id);
        self::assertTrue((bool) $clients[101]->personal_access_client, 'the release still on Passport 12 reads this flag');
    }

    public function test_rolling_the_migration_back_restores_the_old_columns_from_the_new_ones(): void
    {
        $repository = app(ClientRepository::class);
        $personal = $repository->createPersonalAccessGrantClient('Personal');
        $public = $repository->createAuthorizationCodeGrantClient('Assistant', ['http://localhost/cb'], confidential: false);

        $this->rollBackClientMigration();

        $rows = DB::table('oauth_clients')->get()->keyBy('id');

        self::assertTrue((bool) $rows[$personal->id]->personal_access_client);
        self::assertFalse((bool) $rows[$public->id]->personal_access_client);
        self::assertSame('http://localhost/cb', $rows[$public->id]->redirect);
        self::assertNull($rows[$public->id]->secret);
    }

    public function test_an_expired_token_is_refused(): void
    {
        $this->createPersonalAccessClient();
        $user = User::factory()->create();
        $valid = $user->createToken('valid')->accessToken;

        // The signature check reads the real clock, which test time travel does not move, so the
        // token is issued already past its expiry instead.
        Passport::personalAccessTokensExpireIn(now()->subDay());

        try {
            $expired = $user->createToken('already-expired')->accessToken;
        } finally {
            Passport::personalAccessTokensExpireIn(new DateInterval('P1Y'));
        }

        $this->signedInRequest($valid)->assertOk();
        $this->signedInRequest($expired)->assertUnauthorized();
    }

    public function test_a_client_credentials_token_never_signs_in_the_user_whose_id_matches_the_client(): void
    {
        $repository = app(ClientRepository::class);
        $client = $repository->createClientCredentialsGrantClient('Machine client');
        $user = User::factory()->create(['id' => $client->id]);

        $response = $this->postJson('/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => (string) $client->id,
            'client_secret' => $client->plain_secret,
        ])->assertOk();

        $this->signedInRequest($response->json('access_token'))->assertUnauthorized();

        self::assertSame($client->id, $user->id);
    }

    public function test_a_public_authorization_code_client_can_start_an_authorization_flow(): void
    {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient(
            'Assistant',
            ['http://localhost/callback'],
            confidential: false,
        );

        self::assertNull($client->getRawOriginal('secret'));
        self::assertSame(['http://localhost/callback'], $client->redirect_uris);
        self::assertTrue($client->hasGrantType('authorization_code'));

        $psr = (new PsrHttpFactory)->createRequest(Request::create('/oauth/authorize', 'GET', [
            'response_type' => 'code',
            'client_id' => (string) $client->id,
            'redirect_uri' => 'http://localhost/callback',
            'code_challenge' => str_repeat('a', 43),
            'code_challenge_method' => 'S256',
            'state' => 'xyz',
        ]));

        $authorization = $this->app->make(AuthorizationServer::class)->validateAuthorizationRequest($psr);

        self::assertSame((string) $client->id, $authorization->getClient()->getIdentifier());
    }

    public function test_passports_json_api_routes_are_not_registered(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri());

        $json = $uris->filter(fn (string $uri): bool => preg_match('#^oauth/(clients|tokens|scopes|personal-access-tokens)#', $uri) === 1);

        self::assertSame([], $json->values()->all());
    }

    public function test_passports_device_code_routes_are_not_registered(): void
    {
        $uris = collect(Route::getRoutes()->getRoutes())->map(fn ($route): string => $route->uri());

        $device = $uris->filter(fn (string $uri): bool => preg_match('#^oauth/device#', $uri) === 1);

        self::assertSame([], $device->values()->all());
        $this->postJson('/oauth/device/code')->assertNotFound();
    }

    private function signedInRequest(string $token): \Illuminate\Testing\TestResponse
    {
        $this->app->make('auth')->forgetGuards();
        Once::flush();

        return $this->withToken($token)->getJson('/api/v1/me');
    }

    private function rollBackClientMigration(): void
    {
        Artisan::call('migrate:rollback', ['--path' => self::MIGRATION, '--force' => true]);

        self::assertFalse(Schema::hasColumn('oauth_clients', 'grant_types'));
    }

    private function runClientMigration(): void
    {
        Artisan::call('migrate', ['--path' => self::MIGRATION, '--force' => true]);

        self::assertTrue(Schema::hasColumn('oauth_clients', 'grant_types'));
    }

    /**
     * @param array<string, mixed> $attributes
     */
    private function insertPassport12Client(array $attributes): void
    {
        DB::table('oauth_clients')->insert($attributes + [
            'user_id' => null,
            'name' => 'Stored by Passport 12',
            'secret' => null,
            'provider' => null,
            'redirect' => '',
            'personal_access_client' => false,
            'password_client' => false,
            'revoked' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
