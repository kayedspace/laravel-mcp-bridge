<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Http\Middleware\EnsureMcpAccess;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;

describe('the consent screen', function (): void {
    beforeEach(function (): void {
        // Passport's authorize route, as `passport.middleware` wraps it.
        app('router')->get('oauth/authorize', fn (): string => 'Approve Claude?')->middleware(['web', EnsureMcpAccess::class]);
    });

    it('turns away an account the accessMcp gate denies, before it can approve a client', function (): void {
        Gate::define('accessMcp', fn (TestUser $user): bool => $user->getAuthIdentifier() === 1);

        $this->actingAs(new TestUser(2))->get('/oauth/authorize')->assertForbidden();
        $this->actingAs(new TestUser(1))->get('/oauth/authorize')->assertOk()->assertSee('Approve Claude?');
    });

    it('lets an account through when the gate allows it any one server', function (): void {
        Gate::define('accessMcp', fn (TestUser $user, string $server): bool => $server === 'ops');

        $this->actingAs(new TestUser(2))->get('/oauth/authorize')->assertOk();
    });

    it('passes nobody signed in, and everyone while no gate is defined', function (): void {
        $this->get('/oauth/authorize')->assertOk();
        $this->actingAs(new TestUser(2))->get('/oauth/authorize')->assertOk();
    });
});

it('serves a package token and another guard\'s token on one server with auth:mcp-bridge,api', function (): void {
    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->timestamps();
    });
    createTokensTable();
    config()->set('auth.providers.users.model', AgentUser::class);
    config()->set('auth.guards.mcp-bridge', ['driver' => 'mcp-bridge', 'provider' => 'users']);
    // Stands in for Passport's guard: it knows only its own tokens.
    Auth::viaRequest('stand-in-oauth', fn (Request $request): ?TestUser => $request->bearerToken() === 'oauth-access-token' ? new TestUser(5) : null);
    config()->set('auth.guards.api', ['driver' => 'stand-in-oauth']);

    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        if ($route->uri() === 'mcp' && in_array('POST', $route->methods(), true)) {
            $own = array_values(array_filter((array) ($route->getAction()['middleware'] ?? []), fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'Laravel\\Mcp\\')));
            $route->setAction([...$route->getAction(), 'middleware' => [...$own, 'auth:mcp-bridge,api']]);
            $route->computedMiddleware = null;
        }
    }

    $owner = AgentUser::query()->create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'x']);
    $package = $owner->createMcpToken('agent', ['*'])->plainText;

    $list = function (string $token): int {
        auth()->forgetGuards();

        return $this->postJson('/mcp', [
            'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
            'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => [], 'io.modelcontextprotocol/clientInfo' => ['name' => 'pest', 'version' => '1']]],
        ], ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list', 'Authorization' => "Bearer {$token}"])->status();
    };

    // The package's guard does not know the OAuth token, and lets the next guard try it.
    expect($list($package))->toBe(200)
        ->and($list('oauth-access-token'))->toBe(200)
        ->and($list('neither'))->toBe(401);
});
