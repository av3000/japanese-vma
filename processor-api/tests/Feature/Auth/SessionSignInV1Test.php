<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Auth\Concerns\InteractsWithSessionCookie;
use Tests\Support\CreatesPersonalAccessClient;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * The website signs in with an HttpOnly session cookie; Bearer tokens stay for other callers.
 */
class SessionSignInV1Test extends TestCase
{
    use CreatesPersonalAccessClient, InteractsWithSessionCookie, RefreshDatabase, SeedsBaselineData;

    private const VALID_PASSWORD = 'Str0ng!Passw0rd#42';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->createPersonalAccessClient();
    }

    public function test_signing_in_from_the_website_sets_a_locked_down_session_cookie_and_no_token(): void
    {
        $this->createMember();

        $response = $this->asWebsite()->postJson('/api/v1/login', $this->credentials())->assertOk();

        $cookie = $response->getCookie(config('session.cookie'), false);

        self::assertNotNull($cookie, 'the response must set the session cookie');
        self::assertTrue($cookie->isHttpOnly());
        self::assertTrue($cookie->isSecure());
        self::assertSame('lax', $cookie->getSameSite());

        $response->assertJsonMissingPath('data.access_token');
        $response->assertJsonMissingPath('data.token_type');
    }

    public function test_signing_in_replaces_the_session_id(): void
    {
        $this->createMember();

        $csrfCookie = $this->asWebsite()->getJson('/api/sanctum/csrf-cookie');
        $before = $csrfCookie->getCookie(config('session.cookie'), false)?->getValue();
        $this->carrySessionFrom($csrfCookie);

        $login = $this->asWebsite()->postJson('/api/v1/login', $this->credentials())->assertOk();
        $after = $login->getCookie(config('session.cookie'), false)?->getValue();

        self::assertNotNull($before);
        self::assertNotNull($after);
        self::assertNotSame($before, $after);
    }

    public function test_the_session_cookie_authenticates_me_until_logout(): void
    {
        $member = $this->createMember();

        $login = $this->asWebsite()->postJson('/api/v1/login', $this->credentials())->assertOk();

        $this->carrySessionFrom($login);

        $this->asWebsite()->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.uuid', $member->uuid);

        $this->asWebsite()->withCarriedXsrfHeader()->postJson('/api/v1/logout')->assertOk();

        // The same cookie that worked before the sign-out is replayed: its session is gone.
        $this->app['auth']->forgetGuards();

        $this->asWebsite()->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_registering_from_the_website_signs_the_user_in(): void
    {
        $register = $this->asWebsite()->postJson('/api/v1/register', [
            'name' => 'newcomer',
            'email' => 'newcomer@gmail.com',
            'password' => self::VALID_PASSWORD,
            'password_confirmation' => self::VALID_PASSWORD,
        ])->assertCreated();

        $register->assertJsonMissingPath('data.access_token');
        $register->assertJsonMissingPath('data.token_type');

        $this->carrySessionFrom($register);

        $this->asWebsite()->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.email', 'newcomer@gmail.com');
    }

    public function test_a_cookie_request_without_a_csrf_token_is_rejected(): void
    {
        $this->createMember();
        $this->enforceCsrfProtection();

        $csrfCookie = $this->asWebsite()->getJson('/api/sanctum/csrf-cookie');
        $this->carrySessionFrom($csrfCookie);

        $login = $this->asWebsite()->withCarriedXsrfHeader()->postJson('/api/v1/login', $this->credentials())->assertOk();
        $this->carrySessionFrom($login);

        $this->asWebsite()->postJson('/api/v1/logout')->assertStatus(419);

        $this->app['auth']->forgetGuards();

        $this->asWebsite()->withCarriedXsrfHeader()->postJson('/api/v1/logout')->assertOk();
    }

    public function test_a_cookie_from_an_origin_not_listed_as_stateful_is_ignored(): void
    {
        $this->createMember();

        $login = $this->asWebsite()->postJson('/api/v1/login', $this->credentials())->assertOk();
        $this->carrySessionFrom($login);

        $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Referer' => 'https://evil.example',
        ])->withCredentials()->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_signing_in_without_a_browser_session_is_a_bad_request(): void
    {
        $this->createMember();

        $this->postJson('/api/v1/login', $this->credentials())
            ->assertStatus(400)
            ->assertJsonPath('title', 'Session unavailable')
            ->assertJsonPath('detail', 'Signing in needs a browser session from the website. Other callers use a Passport token.');
    }

    public function test_a_bearer_logout_still_revokes_only_that_token(): void
    {
        $member = $this->createMember();

        $token = $member->createToken('integration')->accessToken;
        $other = $member->createToken('other-integration');

        $this->withToken($token)->postJson('/api/v1/logout')->assertOk();

        self::assertSame(1, $member->tokens()->where('revoked', true)->count());
        self::assertFalse((bool) $member->tokens()->whereKey($other->token->getKey())->firstOrFail()->revoked);
    }

    private function createMember(): User
    {
        return User::factory()->create([
            'email' => 'member@gmail.com',
            'password' => Hash::make(self::VALID_PASSWORD),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function credentials(): array
    {
        return ['email' => 'member@gmail.com', 'password' => self::VALID_PASSWORD];
    }
}
