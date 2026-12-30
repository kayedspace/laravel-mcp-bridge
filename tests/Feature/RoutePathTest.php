<?php

declare(strict_types=1);

/*
 * The address a route tool's request goes to. A path value is part of it, so
 * a value the agent chose could name a route nobody made a tool of.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Route;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Manifest\CompileResult;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\Http\EchoRouteController;

/** Routes that answer their own name, each made a tool. */
function pathRoutes(Closure $routes): CompileResult
{
    config(['mcp-bridge.mode' => 'opt-out', 'mcp-bridge.security.destructive' => 'allow']);

    Route::middleware('api')->prefix('api')->name('api.')->group($routes);

    return app(ManifestCompiler::class)->compile();
}

function toolFor(CompileResult $compiled, string $route): ToolDefinition
{
    return Arr::first($compiled->definitions, fn (ToolDefinition $tool): bool => str_starts_with($tool->candidateId, "route:api.{$route}:"))
        ?? throw new RuntimeException("No tool was made of [{$route}].");
}

/** @param array<string, mixed> $arguments */
function callPath(CompileResult $compiled, string $route, array $arguments = []): ToolResult
{
    return app(ToolRunner::class)->run(callTool(toolFor($compiled, $route), $arguments));
}

it('reaches no route but its own, whatever the path value', function (string $value): void {
    $tools = pathRoutes(function (): void {
        Route::delete('parcels', EchoRouteController::class)->name('parcels.clear');
        Route::delete('parcels/all', EchoRouteController::class)->name('parcels.all');
        Route::delete('parcels/{parcel}/items', EchoRouteController::class)->name('items.clear');
        Route::delete('parcels/{parcel}', EchoRouteController::class)->name('parcels.destroy');
    });

    $answer = callPath($tools, 'parcels.destroy', ['parcel' => $value]);

    expect($answer->isError)->toBeTrue()
        ->and($answer->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        ->and(callPath($tools, 'parcels.destroy', ['parcel' => 'one'])->structured['data'])
        ->toBe(['ran' => 'api.parcels.destroy', 'with' => ['parcel' => 'one']]);
})->with(['another route' => 'all', 'a path below' => '7/items']);

it('calls nothing when a path value is missing, rather than send the hole in the path', function (array $arguments): void {
    $tools = pathRoutes(fn () => Route::delete('parcels/{parcel}', EchoRouteController::class)->name('parcels.destroy'));

    $answer = callPath($tools, 'parcels.destroy', $arguments);

    expect($answer->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
        ->and($answer->structured['errors'])->toHaveKey('parcel');
})->with(['not sent' => [[]], 'empty' => [['parcel' => '']]]);

it('runs its own route when an optional value is left out, and no other', function (): void {
    $tools = pathRoutes(function (): void {
        Route::get('totals/{year?}', EchoRouteController::class)->name('totals.year');
        Route::get('reports', EchoRouteController::class)->name('reports.index');
        Route::get('reports/{year?}', EchoRouteController::class)->name('reports.year');
    });

    expect(callPath($tools, 'totals.year')->structured['data']['ran'])->toBe('api.totals.year')
        ->and(callPath($tools, 'reports.year')->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        ->and(callPath($tools, 'reports.year', ['year' => '2026'])->structured['data']['ran'])->toBe('api.reports.year');
});

it('tells apart two domains that share a path', function (): void {
    $tools = pathRoutes(function (): void {
        Route::domain('admin.example.com')->get('stats/{day}', EchoRouteController::class)->whereNumber('day')->name('admin.stats');
        Route::domain('shop.example.com')->get('stats/{day}', EchoRouteController::class)->name('shop.stats');
    });

    app()->instance('request', Request::create('https://shop.example.com/mcp'));

    expect(callPath($tools, 'shop.stats', ['day' => 'today'])->structured['data']['ran'])->toBe('api.shop.stats')
        ->and(callPath($tools, 'admin.stats', ['day' => 1])->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        // Each tool's inputs are read from its own route too.
        ->and(toolFor($tools, 'admin.stats')->input->get('day')?->type->value)->toBe('integer')
        ->and(toolFor($tools, 'shop.stats')->input->get('day')?->type->value)->toBe('string');
});
