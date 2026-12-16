<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Infrastructure\Persistence\Models\User;
use DateInterval;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Once;
use Laravel\Passport\Passport;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\CreatesPersonalAccessClient;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * AC-4: an assistant's token works only on the signed-in MCP server, and that server accepts only
 * such tokens. The two sides are two guards on one guard class, so each case runs both ways.
 */
final class McpTokenBoundaryTest extends TestCase
{
    use ConnectsAnAssistant;
    use CreatesPersonalAccessClient;
    use RefreshDatabase;
    use SeedsBaselineData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->createPersonalAccessClient();
    }

    protected function tearDown(): void
    {
        Passport::tokensExpireIn(new DateInterval('PT1H'));

        parent::tearDown();
    }

    public function test_an_assistants_token_is_refused_on_a_v1_endpoint(): void
    {
        $assistant = $this->connectAssistant(User::factory()->create());

        $this->v1($assistant['access_token'])->assertUnauthorized();
    }

    public function test_an_assistants_token_is_refused_on_broadcast_authorisation(): void
    {
        $assistant = $this->connectAssistant(User::factory()->create());

        $this->freshGuards();

        $this->withToken($assistant['access_token'])
            ->postJson('/api/broadcasting/auth', ['socket_id' => '1234.5678', 'channel_name' => 'private-anything'])
            ->assertUnauthorized();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function scopesThatAreNotTheAssistantScope(): array
    {
        return ['no scope' => [''], 'the wildcard' => ['*']];
    }

    #[DataProvider('scopesThatAreNotTheAssistantScope')]
    public function test_an_assistant_that_asks_for_a_wider_scope_gets_a_token_that_works_nowhere(string $scope): void
    {
        $assistant = $this->connectAssistant(User::factory()->create(), scope: $scope);

        $this->v1($assistant['access_token'])->assertUnauthorized();
        $this->callTool($assistant['access_token'], 'my_lists', ['kind' => 'kanji'])->assertUnauthorized();
    }

    public function test_a_personal_access_token_is_refused_on_the_signed_in_server_and_still_works_on_v1(): void
    {
        $user = User::factory()->create();
        $personal = $user->createToken('personal', ['*'])->accessToken;

        $this->v1($personal)->assertOk();
        $this->callTool($personal, 'my_lists', ['kind' => 'kanji'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate');
    }

    public function test_a_personal_access_token_that_carries_the_assistant_scope_is_still_refused_on_the_signed_in_server(): void
    {
        $user = User::factory()->create();
        $personal = $user->createToken('personal', ['mcp:use'])->accessToken;

        $this->callTool($personal, 'my_lists', ['kind' => 'kanji'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate');
    }

    public function test_a_token_without_the_exact_scope_is_refused_on_the_signed_in_server(): void
    {
        $user = User::factory()->create();

        foreach ([[], ['*']] as $scopes) {
            $token = $user->createToken('scoped', $scopes)->accessToken;

            $this->callTool($token, 'my_lists', ['kind' => 'kanji'])->assertUnauthorized();
        }
    }

    public function test_an_expired_assistant_token_gets_401_with_the_metadata_pointer(): void
    {
        // The signature check reads the real clock, which test time travel does not move, so the
        // token is issued already past its expiry instead.
        Passport::tokensExpireIn(now()->subDay());
        $expired = $this->connectAssistant(User::factory()->create());

        $this->callTool($expired['access_token'], 'my_lists', ['kind' => 'kanji'])
            ->assertUnauthorized()
            ->assertHeader('WWW-Authenticate');
    }

    public function test_a_revoked_assistant_token_is_refused(): void
    {
        $assistant = $this->connectAssistant(User::factory()->create());

        \DB::table('oauth_access_tokens')->update(['revoked' => true]);

        $this->callTool($assistant['access_token'], 'my_lists', ['kind' => 'kanji'])->assertUnauthorized();
    }

    private function v1(string $token): \Illuminate\Testing\TestResponse
    {
        $this->freshGuards();

        return $this->withToken($token)->getJson('/api/v1/me');
    }

    private function freshGuards(): void
    {
        $this->app->make('auth')->forgetGuards();
        Once::flush();
    }
}
