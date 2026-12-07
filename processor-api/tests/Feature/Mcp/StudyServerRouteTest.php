<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * `/mcp/study` exists only while `study_mcp.enabled` is true. Routes are registered when the
 * application boots, so the disabled case sets the variable and boots a fresh application.
 */
final class StudyServerRouteTest extends TestCase
{
    private const HEADERS = ['Accept' => 'application/json, text/event-stream'];

    private string|false $originalSetting = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalSetting = getenv('STUDY_MCP_ENABLED');
    }

    protected function tearDown(): void
    {
        $this->setStudyMcpEnabled($this->originalSetting === false ? null : $this->originalSetting);

        parent::tearDown();
    }

    public function test_the_server_lists_only_read_only_tools_and_needs_no_csrf_token(): void
    {
        $this->assertTrue(config('study_mcp.enabled'));

        $initialize = $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'phpunit', 'version' => '1'],
        ]);

        $initialize->assertOk()->assertJsonPath('result.serverInfo.name', 'Japanese study');

        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');

        $this->assertContains('lookup_word', array_column($tools, 'name'));
        $this->assertContains('lookup_kanji', array_column($tools, 'name'));
        $this->assertContains('find_articles', array_column($tools, 'name'));
        $this->assertContains('read_article', array_column($tools, 'name'));
        $this->assertContains('find_decks', array_column($tools, 'name'));
        $this->assertContains('get_flashcards', array_column($tools, 'name'));

        foreach ($tools as $tool) {
            $this->assertTrue($tool['annotations']['readOnlyHint'], $tool['name'].' must be read-only');
            $this->assertArrayHasKey('inputSchema', $tool);
            $this->assertArrayHasKey('outputSchema', $tool);
        }
    }

    public function test_the_instructions_a_client_reads_at_initialize_name_every_tool_and_both_chains(): void
    {
        $instructions = $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities' => (object) [],
            'clientInfo' => ['name' => 'phpunit', 'version' => '1'],
        ])->assertOk()->json('result.instructions');

        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');

        foreach (array_column($tools, 'name') as $name) {
            $this->assertStringContainsString($name, $instructions, "The instructions must name {$name}");
        }

        $this->assertStringContainsString('find_articles → read_article', $instructions);
        $this->assertStringContainsString('find_decks → get_flashcards', $instructions);
        $this->assertStringContainsString('levels may be missing', $instructions);
        $this->assertStringNotContainsString('more tools to come', $instructions);
    }

    /**
     * Clients validate every result against the tool's advertised output schema, and JSON Schema
     * applies `type` and `enum` separately: a field typed `["string", "null"]` whose enum lists only
     * strings still rejects null. One such field made every word lookup fail in Claude Code,
     * because no word has a level yet.
     */
    public function test_every_nullable_enum_in_an_output_schema_allows_null(): void
    {
        $tools = $this->rpc('tools/list')->assertOk()->json('result.tools');

        foreach ($tools as $tool) {
            foreach ($this->nullableEnums($tool['outputSchema'], $tool['name']) as $path => $enum) {
                $this->assertContains(null, $enum, "{$path} allows null by type, so its enum must list null too");
            }
        }
    }

    public function test_the_route_is_not_registered_when_the_setting_is_off(): void
    {
        $this->setStudyMcpEnabled('false');
        $this->refreshApplication();

        $this->assertFalse(config('study_mcp.enabled'));
        $this->rpc('tools/list')->assertNotFound();
    }

    /**
     * @param array<string, mixed> $params
     */
    private function rpc(string $method, array $params = []): TestResponse
    {
        return $this->postJson('/mcp/study', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => $params === [] ? (object) [] : $params,
        ], self::HEADERS);
    }

    /**
     * Every schema node, at any depth, whose type includes null and which has an enum.
     *
     * @param array<string, mixed> $schema
     *
     * @return array<string, array<int, mixed>> the enum of each such node, keyed by its path
     */
    private function nullableEnums(array $schema, string $path): array
    {
        $found = [];
        $types = (array) ($schema['type'] ?? []);

        if (in_array('null', $types, true) && isset($schema['enum'])) {
            $found[$path] = $schema['enum'];
        }

        foreach ($schema['properties'] ?? [] as $name => $property) {
            $found += $this->nullableEnums($property, "{$path}.{$name}");
        }

        if (isset($schema['items']) && is_array($schema['items'])) {
            $found += $this->nullableEnums($schema['items'], "{$path}[]");
        }

        return $found;
    }

    private function setStudyMcpEnabled(?string $value): void
    {
        if ($value === null) {
            putenv('STUDY_MCP_ENABLED');
            unset($_ENV['STUDY_MCP_ENABLED'], $_SERVER['STUDY_MCP_ENABLED']);

            return;
        }

        putenv("STUDY_MCP_ENABLED={$value}");
        $_ENV['STUDY_MCP_ENABLED'] = $value;
        $_SERVER['STUDY_MCP_ENABLED'] = $value;
    }
}
