<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use KayedSpace\McpBridge\Contracts\ExecutesTools;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\PaymentController;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;

beforeEach(function (): void {
    config([
        'mcp-bridge.mode' => 'opt-in',
        'mcp-bridge.execution.idempotency.header' => 'Idempotency-Key',
        'mcp-bridge.execution.forward_headers' => ['Idempotency-Key'],
        'mcp-bridge.routes' => [
            'api.v1.payments.store' => ['tool' => true],
            'api.v1.payments.index' => ['tool' => true],
        ],
    ]);

    Route::post('api/v1/payments', [PaymentController::class, 'store'])->name('api.v1.payments.store');
    Route::get('api/v1/payments', [PaymentController::class, 'index'])->name('api.v1.payments.index');
});

function paymentTool(string $routeName): ToolDefinition
{
    foreach (app(ManifestCompiler::class)->compile()->definitions as $definition) {
        if ($definition->candidateId === "route:{$routeName}:".($routeName === 'api.v1.payments.store' ? 'POST' : 'GET')) {
            return $definition;
        }
    }

    throw new RuntimeException("No tool for [{$routeName}].");
}

/** @param array<string, mixed> $arguments */
function sentKey(ToolDefinition $tool, array $arguments, ?string $key, string $requestId = 'request-1', int $actor = 1): mixed
{
    $result = app(ExecutesTools::class)->execute(new ToolCall(
        definition: $tool,
        arguments: $arguments,
        actor: new TestUser($actor),
        requestId: $requestId,
        idempotencyKey: $key,
    ));

    return $result->payload['data']['key'];
}

it('sends the same header on a retry with the same key, and another for other arguments or another caller', function (): void {
    $tool = paymentTool('api.v1.payments.store');

    $first = sentKey($tool, ['amount' => 5], 'pay-1', 'request-1');

    expect($first)->toMatch('/^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/')
        ->and(sentKey($tool, ['amount' => 5], 'pay-1', 'request-2'))->toBe($first)
        ->and(sentKey($tool, ['amount' => 6], 'pay-1'))->not->toBe($first)
        ->and(sentKey($tool, ['amount' => 5], 'pay-1', actor: 2))->not->toBe($first);
});

it('sends the request id when the agent sent no key, so every call is new to the route', function (): void {
    expect(sentKey(paymentTool('api.v1.payments.store'), ['amount' => 5], null, 'request-9'))->toBe('request-9');
});

it('beats a forwarded header, and leaves a read alone', function (): void {
    $outer = Request::create('/mcp', 'POST');
    $outer->headers->set('Idempotency-Key', 'from-the-client');
    app()->instance('request', $outer);

    expect(sentKey(paymentTool('api.v1.payments.store'), [], null, 'request-3'))->toBe('request-3')
        ->and(sentKey(paymentTool('api.v1.payments.index'), [], null))->toBe('from-the-client');
});

it('sends nothing while the setting is null', function (): void {
    config(['mcp-bridge.execution.idempotency.header' => null, 'mcp-bridge.execution.forward_headers' => []]);

    expect(sentKey(paymentTool('api.v1.payments.store'), [], 'pay-1'))->toBeNull();
});
