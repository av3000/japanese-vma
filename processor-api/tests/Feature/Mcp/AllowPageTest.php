<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Infrastructure\Persistence\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ConnectsAnAssistant;
use Tests\Support\SeedsBaselineData;
use Tests\TestCase;

/**
 * The "Allow" page and the way to it: AC-1 (the page and its two buttons) and the backend half
 * of AC-2 (a signed-out visitor goes to the website's login and returns to the same request).
 */
final class AllowPageTest extends TestCase
{
    use ConnectsAnAssistant;
    use RefreshDatabase;
    use SeedsBaselineData;

    private const WEBSITE = 'https://site.example';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedBaselineData();
        config(['app.frontend_url' => self::WEBSITE]);
    }

    public function test_a_signed_out_visitor_is_sent_to_the_websites_login_with_the_request_to_return_to(): void
    {
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');
        $query = http_build_query($this->authorizeQuery($clientId, Str::random(64)));

        $response = $this->get('/oauth/authorize?'.$query);

        $response->assertRedirect(self::WEBSITE.'/login?'.http_build_query(['returnTo' => '/oauth/authorize?'.$query]));
    }

    public function test_the_page_names_the_assistant_where_it_goes_and_what_it_may_do(): void
    {
        $learner = User::factory()->create(['name' => 'Haruka Tanaka']);
        $clientId = (string) $this->registerAssistant(name: 'Claude Code')->assertCreated()->json('client_id');

        $page = $this->openAllowPage($learner, $clientId, Str::random(64));

        $page->assertOk();
        $page->assertSee('Allow Claude Code?');
        $page->assertSee('Haruka Tanaka');
        $page->assertSee(self::ASSISTANT_REDIRECT);
        $page->assertSee('save a finished quiz as a study session, and change your lists');
        $page->assertSee('>Allow</button>', false);
        $page->assertSee('>Cancel</button>', false);
    }

    public function test_the_page_names_the_app_it_runs_in(): void
    {
        config(['app.name' => 'Study Hub']);
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');

        $page = $this->openAllowPage(User::factory()->create(), $clientId, Str::random(64));

        $page->assertOk();
        $page->assertSee('on Study Hub');
        $page->assertSee('· Study Hub</title>', false);
        $page->assertDontSee('on Laravel');
    }

    public function test_the_page_shows_the_registered_address_when_the_request_names_none(): void
    {
        $learner = User::factory()->create();
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');

        $query = $this->authorizeQuery($clientId, Str::random(64));
        unset($query['redirect_uri']);

        $page = $this->actingAs($learner, 'web')->get('/oauth/authorize?'.http_build_query($query));

        $page->assertOk();
        $page->assertSee(self::ASSISTANT_REDIRECT);
        $page->assertSee('<dd class="where">localhost</dd>', false);
    }

    public function test_the_page_loads_nothing_from_another_site_and_its_forms_post_to_the_same_host(): void
    {
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');

        $html = $this->openAllowPage(User::factory()->create(), $clientId, Str::random(64))->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('#(src|href)\s*=\s*["\']?(https?:)?//#i', $html, 'no script, stylesheet or font from elsewhere');
        $this->assertStringNotContainsString('bunny', $html);
        $this->assertStringNotContainsString('@import', $html);
        $this->assertSame(2, substr_count($html, 'action="/oauth/authorize"'));
        $this->assertSame(2, substr_count($html, 'name="_token"'));
    }

    public function test_a_hostile_assistant_name_is_shown_as_text(): void
    {
        $clientId = (string) $this->registerAssistant(name: '<script>alert(1)</script>')->assertCreated()->json('client_id');

        $html = $this->openAllowPage(User::factory()->create(), $clientId, Str::random(64))->assertOk()->getContent();

        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_cancel_sends_the_assistant_back_with_access_denied_and_no_code(): void
    {
        $learner = User::factory()->create();
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');
        $page = $this->openAllowPage($learner, $clientId, Str::random(64));

        $denied = $this->submitDecision($page, $clientId, 'delete');

        $denied->assertRedirect();
        $location = (string) $denied->headers->get('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith(self::ASSISTANT_REDIRECT, $location);
        $this->assertSame('access_denied', $query['error'] ?? null);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame('abc123', $query['state'] ?? null);
    }

    public function test_a_redirect_the_client_did_not_register_is_refused_and_no_page_is_shown(): void
    {
        $learner = User::factory()->create();
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');

        $query = $this->authorizeQuery($clientId, Str::random(64));
        $query['redirect_uri'] = 'https://evil.example/callback';

        $response = $this->actingAs($learner, 'web')->get('/oauth/authorize?'.http_build_query($query));

        $this->assertNotSame(200, $response->getStatusCode());
        $response->assertDontSee('Allow');
    }

    public function test_approving_after_the_session_ended_goes_to_the_websites_login_and_not_to_an_error(): void
    {
        $clientId = (string) $this->registerAssistant()->assertCreated()->json('client_id');

        $this->post('/oauth/authorize', ['client_id' => $clientId, 'auth_token' => 'x'])
            ->assertRedirect(self::WEBSITE.'/login');
    }
}
