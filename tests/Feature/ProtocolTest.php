<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Event;
use KayedSpace\McpBridge\Contracts\AuthorizesTools;
use KayedSpace\McpBridge\Contracts\GrantsMcpScopes;
use KayedSpace\McpBridge\Events\ToolCalled;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Security\KillSwitch;
use KayedSpace\McpBridge\Security\TokenScopes;
use KayedSpace\McpBridge\Server\GeneratedServer;
use KayedSpace\McpBridge\Tests\Fixtures\CoursePrompt;
use KayedSpace\McpBridge\Tests\Fixtures\HandbookResource;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;
use KayedSpace\McpBridge\Tests\Fixtures\TokenUser;
use KayedSpace\McpBridge\Tests\Fixtures\WeatherTool;
use Laravel\Mcp\Server\Transport\FakeTransporter;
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

describe('page_size', function (): void {
    /** @return array{0: int, 1: bool} how many tools a page has, and whether another follows */
    $page = function (array $params = [], string $path = '/mcp'): array {
        test()->actingAs(new TestUser, 'mcp-bridge');
        $result = rpc('tools/list', $params, path: $path)['result'];

        return [count($result['tools']), isset($result['nextCursor'])];
    };

    it('sets how many tools one page of a server\'s list has, on that server alone', function () use ($page): void {
        config(['mcp-bridge.servers.default.page_size' => 3]);

        expect($page())->toBe([3, true])
            // A client that asks for a size of its own still gets it.
            ->and($page(['per_page' => 5]))->toBe([5, true]);

        config(['mcp-bridge.servers.default.page_size' => null, 'mcp-bridge.servers.ops.page_size' => 3]);

        expect($page()[0])->toBeGreaterThan(5);
    });

    it('never makes a page empty or larger than laravel/mcp allows', function (mixed $size, int $expected): void {
        config(['mcp-bridge.servers.default.page_size' => $size]);
        $server = app(GeneratedServer::class, ['transport' => new FakeTransporter]);

        expect($server->createContext()->perPage())->toBe($expected);
    })->with([[0, 1], [-5, 1], ['20', 20], [500, 50], ['many', 15], [null, 15]]);
});

describe('asking what a person holds', function (): void {
    beforeEach(function (): void {
        // Every tool asks for a scope, so listing them asks about the person for each.
        config(['mcp-bridge.security.default_scopes' => ['read' => 'mcp:read', 'write' => 'mcp:write']]);
        app(Gate::class)->define('run-reports', fn (): bool => true);
        app(ManifestRepository::class)->write(app(ManifestCompiler::class)->compile()->definitions);

        $this->person = new class implements GrantsMcpScopes
        {
            /** @var array<string, list<string>|null> what each person holds, by their id */
            public array $holds = [];

            /** @var list<string> */
            public array $asked = [];

            public function for(Authenticatable $user, string $server): ?array
            {
                $this->asked[] = $id = (string) $user->getAuthIdentifier();

                return $this->holds[$id] ?? null;
            }
        };
        app()->instance(GrantsMcpScopes::class, $this->person);

        $this->signIn = function (int $id): void {
            test()->actingAs(new TokenUser(['*'], $id), 'mcp-bridge');
        };
        $this->listed = fn (): array => array_column(rpc('tools/list')['result']['tools'], 'name');
    });

    it('asks once for a whole list, a null answer included, and again for the next message', function (?array $holds): void {
        ($this->signIn)(7);
        $this->person->holds = ['7' => $holds];

        expect(count(($this->listed)()))->toBeGreaterThan(5)
            ->and($this->person->asked)->toBe(['7']);

        ($this->listed)();

        expect($this->person->asked)->toBe(['7', '7']);
    })->with(['a list' => [['*']], 'no opinion' => [null]]);

    it('sees a level lowered between two messages of one process', function (): void {
        ($this->signIn)(7);
        $this->person->holds = ['7' => ['*']];

        expect(($this->listed)())->toContain('list_courses');

        $this->person->holds = ['7' => []];

        expect(($this->listed)())->not->toContain('list_courses')
            ->and(rpc('tools/call', ['name' => 'list_courses', 'arguments' => []], 'list_courses')['result']['isError'])->toBeTrue();
    });

    it('never gives one person what another was found to hold', function (): void {
        $this->person->holds = ['7' => ['*'], '8' => []];
        $gate = app(AuthorizesTools::class);
        $tool = toolNamed('list_courses');
        $seen = app(TokenScopes::class)->remembering(function () use ($gate, $tool): array {
            [$ann, $bob] = [new TokenUser(['*'], 7), new TokenUser(['*'], 8)];

            return [$gate->visible($tool, $ann), $gate->visible($tool, $bob), $gate->visible($tool, $ann)];
        });

        expect($seen)->toBe([true, false, true])->and($this->person->asked)->toBe(['7', '8']);
    });

    it('asks only the tool a call names whether this person may see it', function (): void {
        ($this->signIn)(7);
        $asked = [];
        app(Gate::class)->define('run-reports', function () use (&$asked): bool {
            $asked[] = 'run-reports';

            return true;
        });

        expect(rpc('tools/call', ['name' => 'list_courses', 'arguments' => []], 'list_courses')['result']['isError'])->toBeFalse()
            ->and($asked)->toBe([])
            // Once to find the tool, and again to let it run.
            ->and($this->person->asked)->toBe(['7', '7']);
    });

    it('asks again before each tool runs, so a call that lowered the level ends the calls sent with it', function (): void {
        config(['mcp-bridge.tool_search_threshold' => 1]);
        ($this->signIn)(7);
        $this->person->holds = ['7' => ['*']];
        Event::listen(ToolCalled::class, function (): void {
            $this->person->holds = ['7' => []];
        });

        $result = rpc('tools/call', ['name' => 'execute_tools', 'arguments' => ['calls' => [
            ['name' => 'list_courses'], ['name' => 'list_courses'],
        ]]], 'execute_tools');
        $answers = json_decode($result['result']['content'][0]['text'], true)['results'];

        expect(array_column($answers, 'isError'))->toBe([false, true])
            ->and($answers[1]['content'][0]['text'])->toContain('needs the scope');
    });
});

it('keeps a built-in tool that is switched off out of the list and the search catalog', function (): void {
    createKillsTable();
    app(Gate::class)->define('run-reports', fn (): bool => true);
    config(['mcp-bridge.sources.job.enabled' => true, 'mcp-bridge.sources.job.paths' => [__DIR__.'/../Fixtures/Jobs'], 'mcp-bridge.tool_search_threshold' => 0]);
    app(ManifestRepository::class)->write(app(ManifestCompiler::class)->compile()->definitions);
    test()->actingAs(new TokenUser(['ops:write'], 7), 'mcp-bridge');
    $listed = fn (): array => array_column(rpc('tools/list', path: '/mcp/ops')['result']['tools'], 'name');

    expect($listed())->toContain('job_status', 'recalculate_course');

    app(KillSwitch::class)->kill('job_status');

    expect($listed())->toContain('recalculate_course')->not->toContain('job_status');

    config(['mcp-bridge.tool_search_threshold' => 1]);
    $searched = rpc('tools/call', ['name' => 'execute_tools', 'arguments' => ['calls' => [
        ['name' => 'job_status', 'arguments' => ['id' => 'x']],
    ]]], 'execute_tools', '/mcp/ops');

    expect($searched['result']['content'][0]['text'])->toContain('No tool named [job_status] is available to you');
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
