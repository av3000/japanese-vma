<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Infrastructure\Persistence\Models\Catalogue;
use App\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Auth\Concerns\InteractsWithSessionCookie;
use Tests\Support\CreatesPersonalAccessClient;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * Every protected route accepts the website's session cookie or a Passport Bearer token.
 */
class SessionOrBearerAccessV1Test extends TestCase
{
    use CreatesPersonalAccessClient, InteractsWithSessionCookie, RefreshDatabase, SeedsBaselineData;

    private const VALID_PASSWORD = 'Str0ng!Passw0rd#42';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        $this->createPersonalAccessClient();
    }

    public function test_a_cookie_session_reaches_a_protected_write_route(): void
    {
        $this->createMember();
        $this->signInAsWebsite();

        $this->asWebsite()->withCarriedXsrfHeader()
            ->postJson('/api/v1/catalogues', $this->cataloguePayload())
            ->assertCreated();
    }

    public function test_a_bearer_token_without_a_cookie_needs_no_csrf_token(): void
    {
        $this->enforceCsrfProtection();

        $token = $this->createMember()->createToken('integration')->accessToken;

        $this->withToken($token)
            ->postJson('/api/v1/catalogues', $this->cataloguePayload())
            ->assertCreated();
    }

    public function test_an_invalid_bearer_token_without_a_cookie_is_unauthorised(): void
    {
        $this->withToken('not-a-token')->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_a_cookie_viewer_is_recognised_on_a_public_route(): void
    {
        $owner = $this->createMember();
        $catalogue = Catalogue::factory()->byUser($owner)->create([
            'title' => 'Private Catalogue',
            'description' => 'Only the owner may open this',
            'publicity' => 0,
            'type' => 5,
        ]);

        // An anonymous visitor is refused a private catalogue (covered by ShowCatalogueTest), so
        // opening it with only the cookie proves the viewer was recognised.
        $this->signInAsWebsite();

        $this->asWebsite()->getJson("/api/v1/catalogues/{$catalogue->uuid}")->assertOk();
    }

    public function test_cors_no_longer_admits_other_origins(): void
    {
        $response = $this->withHeaders([
            'Origin' => 'https://evil.example',
            'Access-Control-Request-Method' => 'GET',
        ])->call('OPTIONS', '/api/v1/kanjis');

        self::assertFalse($response->headers->has('Access-Control-Allow-Origin'));
    }

    private function createMember(): User
    {
        return User::factory()->create([
            'email' => 'member@gmail.com',
            'password' => Hash::make(self::VALID_PASSWORD),
        ]);
    }

    private function signInAsWebsite(): void
    {
        $login = $this->asWebsite()->postJson('/api/v1/login', [
            'email' => 'member@gmail.com',
            'password' => self::VALID_PASSWORD,
        ])->assertOk();

        $this->carrySessionFrom($login);
    }

    /**
     * @return array<string, mixed>
     */
    private function cataloguePayload(): array
    {
        return ['title' => 'Tokyo Words', 'type' => 7];
    }
}
