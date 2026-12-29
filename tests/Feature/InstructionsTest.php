<?php

declare(strict_types=1);

use KayedSpace\McpBridge\Server\Instructions;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;

beforeEach(function (): void {
    config(['mcp-bridge.mode' => 'opt-in']);
    defineApiRoutes();
});

it('tells the agent only about what the server serves', function (): void {
    $text = app(Instructions::class)->for('default');

    expect($text)->toContain('own API')
        ->toContain('refused, and the refusal names the ones it accepts')
        ->toContain('Lists take filter, sort, include')
        ->toContain('confirmation handle')
        ->toContain('idempotency_key')
        ->toContain('MCP_BRIDGE_SCOPE')
        ->toContain('app://routes')
        ->toContain('upload_file')
        ->not->toContain('job_status')
        ->not->toContain('app://records');
});

it('describes a confirmation where a tool asks for one, not where one is destructive', function (array $routes, bool $described): void {
    // Without the one route whose own code asks for a confirmation.
    config(['mcp-bridge.security.destructive' => 'allow', 'mcp-bridge.discovery.exclude' => ['api/v1/courses/purge'], 'mcp-bridge.routes' => $routes]);

    expect(str_contains(app(Instructions::class)->for('default'), 'confirmation handle'))->toBe($described);
})->with([
    'a DELETE route that runs unasked' => [[], false],
    'a harmless route that asks' => [['api.v1.courses.publish' => ['confirm' => true]], true],
]);

it('yields to configured text, and sends nothing when told to', function (): void {
    config(['mcp-bridge.servers.default.instructions' => 'Use these tools for the catalogue only.']);

    expect(app(Instructions::class)->for('default'))->toBe('Use these tools for the catalogue only.');

    config(['mcp-bridge.servers.default.instructions' => false]);

    expect(app(Instructions::class)->for('default'))->toBe('');
});

it('reaches a client at server/discover, where the 2026-07-28 protocol asks for it', function (): void {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $response = test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'server/discover',
        'params' => [
            '_meta' => [
                'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                'io.modelcontextprotocol/clientCapabilities' => [],
                'io.modelcontextprotocol/clientInfo' => ['name' => 'pest', 'version' => '1.0.0'],
            ],
        ],
    ], [
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => 'server/discover',
    ])->assertOk();

    expect($response->json('result.instructions'))->toContain('refused, and the refusal names the ones it accepts');
});

it('reaches an older client at initialize', function (): void {
    test()->actingAs(new TestUser, 'mcp-bridge');

    $response = test()->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-11-25',
            'capabilities' => [],
            'clientInfo' => ['name' => 'pest', 'version' => '1.0.0'],
        ],
    ])->assertOk();

    expect($response->json('result.instructions'))->toContain('refused, and the refusal names the ones it accepts');
});

it('describes the service account when every call runs as one', function (): void {
    config(['mcp-bridge.security.auth' => 'service-account']);

    expect(app(Instructions::class)->for('default'))->toContain('runs as a service account')
        ->not->toContain('owner of the token');
});
