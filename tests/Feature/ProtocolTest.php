<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Event;
use KayedSpace\McpBridge\Events\ToolCalled;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Tests\Fixtures\CoursePrompt;
use KayedSpace\McpBridge\Tests\Fixtures\HandbookResource;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;
use KayedSpace\McpBridge\Tests\Fixtures\TokenUser;
use KayedSpace\McpBridge\Tests\Fixtures\WeatherTool;
use Symfony\Component\HttpFoundation\StreamedResponse;

const PROTOCOL = '2026-07-28';

beforeEach(function () {
    config(['mcp-bridge.mode' => 'opt-in']);

    defineApiRoutes();

    app(ManifestRepository::class)->write(app(ManifestCompiler::class)->compile()->definitions);
});

/**
 * The 2026-07-28 revision is stateless, so every request carries its own
 * protocol version, capabilities and client info rather than negotiating them
 * once in a handshake.
 *
 * @return array<string, mixed>
 */
function meta(): array
{
    return [
        'io.modelcontextprotocol/protocolVersion' => PROTOCOL,
        'io.modelcontextprotocol/clientCapabilities' => [],
        'io.modelcontextprotocol/clientInfo' => ['name' => 'pest', 'version' => '1.0.0'],
    ];
}

/** @param array<string, mixed> $params */
function rpc(string $method, array $params = [], ?string $name = null, string $path = '/mcp'): array
{
    $headers = [
        'MCP-Protocol-Version' => PROTOCOL,
        'Mcp-Method' => $method,
    ];

    if ($name !== null) {
        $headers['Mcp-Name'] = $name;
    }

    $response = test()->postJson($path, [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => [...$params, '_meta' => meta()],
    ], $headers);

    $response->assertOk();

    // A tool answering with several responses streams them; the result is the last.
    if ($response->baseResponse instanceof StreamedResponse) {
        preg_match_all('/^data: (.+)$/m', $response->streamedContent(), $events);

        return json_decode((string) end($events[1]), true);
    }

    return $response->json();
}

it('requires authentication, because the endpoint carries the configured middleware', function () {
    test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => ['_meta' => meta()],
    ], [
        'MCP-Protocol-Version' => PROTOCOL,
        'Mcp-Method' => 'tools/list',
    ])->assertUnauthorized();
});

it('answers a hidden tool exactly as it answers one that does not exist', function () {
    app(Gate::class)->define('run-reports', fn (): bool => true);
    test()->actingAs(new TestUser, 'mcp-bridge');

    // Scoped, and this user holds no token, so it is hidden from them.
    expect(array_column(rpc('tools/list')['result']['tools'], 'name'))->not->toContain('list_reports');

    $hidden = rpc('tools/call', ['name' => 'list_reports', 'arguments' => []], 'list_reports');
    $missing = rpc('tools/call', ['name' => 'no_such_tool', 'arguments' => []], 'no_such_tool');

    expect($hidden['result']['isError'])->toBeTrue()
        ->and($hidden['result']['content'][0]['text'])->toBe('No tool named [list_reports] is available to you. List the tools to see what you can call.')
        ->and(str_replace('no_such_tool', 'list_reports', json_encode($missing)))->toBe(json_encode($hidden));
});

it('answers and audits a name the caller cannot call alike on both sides of the search threshold', function () {
    createAuditTable();
    Event::fake([ToolCalled::class]);
    app(Gate::class)->define('run-reports', fn (): bool => true);
    test()->actingAs(new TestUser, 'mcp-bridge');

    $direct = rpc('tools/call', ['name' => 'list_reports', 'arguments' => []], 'list_reports');

    config(['mcp-bridge.tool_search_threshold' => 1]);

    $searched = rpc('tools/call', ['name' => 'execute_tools', 'arguments' => ['calls' => [
        ['name' => 'list_reports'],
    ]]], 'execute_tools');
    $missing = rpc('tools/call', ['name' => 'execute_tools', 'arguments' => ['calls' => [
        ['name' => 'no_such_tool', 'arguments' => ['secret' => 'hunter2']],
    ]]], 'execute_tools');
    app(DeferredCallbackCollection::class)->invoke();

    $words = $direct['result']['content'][0]['text'];

    expect(json_decode($searched['result']['content'][0]['text'], true)['results'][0]['content'][0]['text'])->toBe($words)
        ->and(json_decode($missing['result']['content'][0]['text'], true)['results'][0]['content'][0]['text'])->toBe(str_replace('list_reports', 'no_such_tool', $words))
        ->and(McpAuditEntry::query()->orderBy('id')->get(['tool', 'source', 'outcome', 'error_code', 'client', 'arguments'])->toArray())->toBe([
            ['tool' => 'list_reports', 'source' => 'route', 'outcome' => 'refused', 'error_code' => 'MCP_BRIDGE_UNKNOWN_TOOL', 'client' => 'pest', 'arguments' => []],
            ['tool' => 'list_reports', 'source' => 'route', 'outcome' => 'refused', 'error_code' => 'MCP_BRIDGE_UNKNOWN_TOOL', 'client' => 'pest', 'arguments' => []],
            ['tool' => 'no_such_tool', 'source' => 'unknown', 'outcome' => 'refused', 'error_code' => 'MCP_BRIDGE_UNKNOWN_TOOL', 'client' => 'pest', 'arguments' => ['secret' => '[redacted]']],
        ]);

    // A name with no definition has nothing for the event to carry.
    Event::assertDispatchedTimes(ToolCalled::class, 2);
});

it('lists the compiled tools over the protocol', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $names = array_column(rpc('tools/list')['result']['tools'], 'name');

    expect($names)->toContain('list_courses', 'get_course', 'create_course')
        ->and($names)->not->toContain('internal_course');
});

it('advertises a usable schema and all four hints for each tool', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $tool = collect(rpc('tools/list')['result']['tools'])->firstWhere('name', 'list_courses');

    expect($tool['description'])->toStartWith('List published courses with optional title search.')
        ->and($tool['inputSchema']['properties'])->toHaveKeys(['filter', 'per_page'])
        ->and($tool['annotations'])->toMatchArray([
            'readOnlyHint' => true,
            'destructiveHint' => false,
            'idempotentHint' => true,
            'openWorldHint' => false,
        ]);
});

it('advertises keyed wildcard fields with a schema for each value', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $tool = collect(rpc('tools/list')['result']['tools'])->firstWhere('name', 'create_course');
    $labels = $tool['inputSchema']['properties']['labels'];

    expect($labels)->toEqual([
        'type' => 'object',
        'additionalProperties' => ['type' => 'string', 'maxLength' => 255],
        'minProperties' => 1,
        'maxProperties' => 8,
    ]);
});

it('preserves list bounds and nullable keyed objects inside list items', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $tool = collect(rpc('tools/list')['result']['tools'])->firstWhere('name', 'create_course');
    $sets = $tool['inputSchema']['properties']['label_sets'];

    expect($sets)->toEqual([
        'type' => 'array',
        'minItems' => 1,
        'maxItems' => 8,
        'items' => [
            'type' => ['object', 'null'],
            'additionalProperties' => ['type' => 'string', 'maxLength' => 255],
            'minProperties' => 1,
        ],
    ]);
});

it('calls a tool over the protocol and returns structured content', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $body = rpc('tools/call', ['name' => 'get_course', 'arguments' => ['course' => 21]], 'get_course');

    expect($body['result']['isError'] ?? false)->toBeFalse()
        ->and($body['result']['structuredContent']['data']['id'])->toBe(21)
        ->and($body['result']['content'][0]['text'])->toBeString();
});

it('returns a validation failure as a tool error rather than a transport error', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $body = rpc('tools/call', ['name' => 'create_course', 'arguments' => ['status' => 'draft']], 'create_course');

    expect($body['result']['isError'])->toBeTrue()
        ->and($body['result']['content'][0]['text'])->toContain('title');
});

describe('cache hints', function () {
    it('tells a client how long it may reuse a tool list', function () {
        test()->actingAs(new TestUser, 'mcp-bridge');

        $result = rpc('tools/list')['result'];

        expect($result['ttlMs'])->toBe(300_000)
            ->and($result['cacheScope'])->toBe('private');
    });

    it('never shares a list that was filtered for the caller', function () {
        // Asked for public, but these tools declare scopes, so one caller's
        // surface must not be served to another from a shared cache.
        config()->set('mcp-bridge.protocol.cache_hints.scope', 'public');

        test()->actingAs(new TestUser, 'mcp-bridge');

        expect(rpc('tools/list')['result']['cacheScope'])->toBe('private');
    });

    it('tells a client not to cache at all when hints are off', function () {
        config()->set('mcp-bridge.protocol.cache_hints.enabled', false);

        test()->actingAs(new TestUser, 'mcp-bridge');

        // laravel/mcp answers every cacheable method either way; a zero
        // lifetime is how the revision spells "do not keep this".
        expect(rpc('tools/list')['result']['ttlMs'])->toBe(0);
    });
});

it('does not serve route tools from the operations endpoint', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    expect(rpc('tools/list', path: '/mcp/ops')['result']['tools'])->toBe([]);
});

it('offers job_status on a server that carries a job tool, and nowhere else', function () {
    app(Gate::class)->define('run-reports', fn (): bool => true);

    config()->set('mcp-bridge.sources.job.enabled', true);
    config()->set('mcp-bridge.sources.job.paths', [__DIR__.'/../Fixtures/Jobs']);

    app(ManifestRepository::class)->write(app(ManifestCompiler::class)->compile()->definitions);

    test()->actingAs(new TokenUser(['ops:write']), 'mcp-bridge');

    expect(array_column(rpc('tools/list', path: '/mcp/ops')['result']['tools'], 'name'))
        ->toContain('recalculate_course', 'job_status');

    test()->actingAs(new TokenUser(['courses:read']), 'mcp-bridge');

    // The default server carries no job tool, so there is nothing to ask about.
    expect(array_column(rpc('tools/list')['result']['tools'], 'name'))->not->toContain('job_status');
});

it('replaces a long tool list with search and execute tools', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    // One tool is already more than none, so the whole surface is nested.
    config(['mcp-bridge.tool_search_threshold' => 1]);

    $names = array_column(rpc('tools/list')['result']['tools'], 'name');

    expect($names)->toContain('search_tools', 'execute_tools')
        ->and($names)->not->toContain('list_courses');
});

it('lists the tools flat when there are fewer than the threshold', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    config(['mcp-bridge.tool_search_threshold' => 500]);

    expect(array_column(rpc('tools/list')['result']['tools'], 'name'))
        ->toContain('list_courses')
        ->not->toContain('search_tools');
});

it('advertises the response envelope for a list tool', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $tool = collect(rpc('tools/list')['result']['tools'])->firstWhere('name', 'list_courses');

    expect($tool['outputSchema']['properties'])->toHaveKeys(['data', 'pagination'])
        ->and($tool['outputSchema']['properties']['data']['type'])->toBe('array')
        ->and($tool['outputSchema']['properties']['pagination']['properties']['per_page']['type'])->toBe('integer')
        ->and($tool['outputSchema']['properties']['pagination']['properties']['has_more']['type'])->toBe('boolean');
});

it('says nothing about the response when nothing is certain', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    // A single-record tool with no declared fields: the shape is whatever the
    // controller returns, so promising a schema would be inventing one.
    $tool = collect(rpc('tools/list')['result']['tools'])->firstWhere('name', 'get_course');

    expect($tool)->not->toHaveKey('outputSchema');
});

it('serves prompts an application registered, and ignores what is not one', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    config(['mcp-bridge.servers.default.prompts' => [CoursePrompt::class, TestUser::class, 'App\\Gone']]);

    // Named by laravel/mcp, not by this package: a passed-through prompt keeps
    // the naming of whatever registers it.
    $names = array_column(rpc('prompts/list')['result']['prompts'], 'name');

    expect($names)->toBe(['course-prompt']);
});

it('serves the application\'s own laravel/mcp tools and resources beside the generated ones', function () {
    test()->actingAs(new TestUser, 'mcp-bridge');

    config([
        'mcp-bridge.servers.default.tools' => [WeatherTool::class, TestUser::class],
        'mcp-bridge.servers.default.resources' => [HandbookResource::class, 'App\\Gone'],
    ]);

    $tools = array_column(rpc('tools/list')['result']['tools'], 'name');
    $resources = array_column(rpc('resources/list')['result']['resources'], 'uri');

    expect($tools)->toContain('weather-tool', 'list_courses')
        ->and($resources)->toContain('file://handbook');

    expect(rpc('tools/call', ['name' => 'weather-tool', 'arguments' => []], 'weather-tool')['result']['content'][0]['text'])->toBe('Sunny.');
});
