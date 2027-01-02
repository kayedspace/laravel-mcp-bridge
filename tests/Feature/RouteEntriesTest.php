<?php

declare(strict_types=1);

use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Facades\McpBridge;
use KayedSpace\McpBridge\Lint\Finding;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\CompileResult;

beforeEach(fn () => config(['mcp-bridge.mode' => 'opt-in']));

function routeTool(string $candidateId, ?CompileResult $result = null): ?ToolDefinition
{
    $result ??= compileFixtures();

    foreach ($result->definitions as $definition) {
        if ($definition->candidateId === $candidateId) {
            return $definition;
        }
    }

    return null;
}

it('opts a route in from its entry, as #[McpTool] does', function (): void {
    expect(routeTool('route:api.v1.courses.internal:GET'))->toBeNull();

    config(['mcp-bridge.routes' => ['api.v1.courses.internal' => ['tool' => true]]]);

    expect(routeTool('route:api.v1.courses.internal:GET'))->not->toBeNull();
});

it('does not opt a route in for an entry that only renames it', function (): void {
    config(['mcp-bridge.routes' => ['api.v1.courses.internal' => ['name' => 'internal_courses']]]);

    expect(routeTool('route:api.v1.courses.internal:GET'))->toBeNull();
});

it('keeps a route #[McpIgnore] marks out, whatever its entry says', function (): void {
    config(['mcp-bridge.routes' => ['api.v1.courses.export' => ['tool' => true]]]);

    expect(routeTool('route:api.v1.courses.export:GET'))->toBeNull();
});

it('asks for confirmation from the entry, and takes its message over the attribute', function (): void {
    config(['mcp-bridge.routes' => [
        'api.v1.courses.internal' => ['tool' => true, 'confirm' => true],
        'api.v1.courses.purge' => ['confirm' => 'Purge them all?'],
    ]]);

    $result = compileFixtures();

    expect(routeTool('route:api.v1.courses.internal:GET', $result)->authority->confirm)->toBeTrue()
        ->and(routeTool('route:api.v1.courses.purge:POST', $result)->authority->confirmMessage)->toBe('Purge them all?');
});

it('never takes away a confirmation or an ability the code asks for', function (): void {
    config(['mcp-bridge.routes' => [
        'api.v1.courses.purge' => ['confirm' => false],
        'api.v1.reports.index' => ['abilities' => ['export-reports']],
    ]]);

    $result = compileFixtures();
    $purge = routeTool('route:api.v1.courses.purge:POST', $result)->authority;

    expect($purge->confirm)->toBeTrue()
        ->and($purge->confirmMessage)->toBe('Permanently purge every archived course?')
        ->and(routeTool('route:api.v1.reports.index:GET', $result)->authority->abilities)->toBe(['run-reports', 'export-reports']);
});

it('adds the scopes and groups of an entry, from the file and from a provider, to those the code declares', function (): void {
    config([
        'mcp-bridge.servers.ops' => ['path' => '/mcp/ops', 'groups' => ['back-office']],
        'mcp-bridge.routes' => [
            'api.v1.reports.index' => ['scopes' => ['reports:export'], 'groups' => ['back-office']],
            'api.v1.courses.internal' => ['tool' => true, 'scopes' => ['courses:internal']],
        ],
    ]);

    McpBridge::routes(['api.v1.courses.internal' => ['scopes' => ['staff'], 'groups' => ['back-office']]]);

    $before = routeTool('route:api.v1.courses.index:GET', $result = compileFixtures());
    $reports = routeTool('route:api.v1.reports.index:GET', $result);
    $internal = routeTool('route:api.v1.courses.internal:GET', $result);

    expect($reports->authority->scopes)->toBe(['reports:read', 'reports:export'])
        ->and($reports->groups)->toBe(['reports', 'back-office'])
        ->and($reports->server)->toBe('ops')
        ->and($internal->authority->scopes)->toBe(['courses:internal', 'staff'])
        ->and($internal->server)->toBe('ops')
        ->and($before->authority->scopes)->toBe([])
        ->and($before->server)->toBe('default');
});

it('takes entries from a service provider over the file, adding to its lists', function (): void {
    config(['mcp-bridge.routes' => [
        'api.v1.courses.internal' => ['tool' => true, 'name' => 'from_file', 'confirm' => 'From the file?', 'abilities' => ['a']],
    ]]);

    McpBridge::routes([
        'api.v1.courses.internal' => ['name' => 'from_provider', 'confirm' => true, 'abilities' => ['b']],
        'api.v1.courses.html' => ['tool' => true],
    ]);

    $result = compileFixtures();
    $internal = routeTool('route:api.v1.courses.internal:GET', $result);

    expect($internal->name)->toBe('from_provider')
        ->and($internal->authority->confirmMessage)->toBe('From the file?')
        ->and($internal->authority->abilities)->toBe(['a', 'b'])
        ->and(routeTool('route:api.v1.courses.html:GET', $result))->not->toBeNull();
});

it('describes a route from its entry, the provider over the file over the attribute, and lints it clean', function (): void {
    config(['mcp-bridge.routes' => [
        'api.v1.courses.internal' => ['tool' => true, 'description' => 'From the file.', 'title' => 'Internal courses'],
        'api.v1.courses.index' => ['description' => 'From the file.'],
    ]]);

    McpBridge::routes(['api.v1.courses.index' => ['description' => 'From the provider.']]);

    $result = compileFixtures();
    $internal = routeTool('route:api.v1.courses.internal:GET', $result);

    expect($internal->title)->toBe('Internal courses')
        ->and($internal->description)->toStartWith('From the file.')
        ->and($internal->origin['description'])->toBe('config')
        ->and(routeTool('route:api.v1.courses.index:GET', $result)->description)->toStartWith('From the provider.')
        ->and(array_filter(
            app(Linter::class)->lint(),
            fn (Finding $finding): bool => $finding->code === 'MCP_BRIDGE_LINT_NO_DESCRIPTION' && $finding->subject === 'route:api.v1.courses.internal:GET',
        ))->toBe([]);
});

it('keeps the file asking for a tool and a confirmation when a provider says otherwise', function (): void {
    config(['mcp-bridge.routes' => ['api.v1.courses.internal' => ['tool' => true, 'confirm' => true]]]);

    McpBridge::routes(['api.v1.courses.internal' => ['tool' => false, 'confirm' => false]]);

    expect(routeTool('route:api.v1.courses.internal:GET')?->authority->confirm)->toBeTrue();
});

it('names an entry for a route discovery never finds', function (): void {
    defineApiRoutes();
    config(['mcp-bridge.routes' => [
        'api.v1.courses.index' => ['rate_limit' => '10/minute'],
        'api.v1.courses.indx' => ['tool' => true],
    ]]);

    $findings = array_values(array_filter(
        app(Linter::class)->lint(),
        fn (Finding $finding): bool => $finding->code === 'MCP_BRIDGE_LINT_UNKNOWN_ROUTE',
    ));

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->subject)->toBe('routes.api.v1.courses.indx');
});
