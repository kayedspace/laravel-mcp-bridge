<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Http\Middleware\EnsureMcpAccess;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;

describe('the consent screen', function (): void {
    beforeEach(function (): void {
        app('router')->middlewareGroup('web', [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class]);

        // Passport's authorize route as Passport registers it: the group
        // carries `passport.middleware`, the route carries `web`.
        Route::group(['prefix' => 'oauth', 'middleware' => [EnsureMcpAccess::class]], function (): void {
            Route::get('/authorize', ['uses' => fn (): string => 'Approve Claude?', 'middleware' => 'web'])->name('passport.authorizations.authorize');
        });
    });

    it('runs after the session has started, though Passport lists it first', function (): void {
        // A request resolves the HTTP kernel before the providers boot.
        app(HttpKernel::class);
        $route = app('router')->getRoutes()->match(Request::create('/oauth/authorize'));
        $order = app('router')->gatherRouteMiddleware($route);

        expect(array_search(StartSession::class, $order, true))->toBeLessThan(array_search(EnsureMcpAccess::class, $order, true));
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

    it('asks the gate for the server the client names, with a sign-in of its own or not', function (): void {
        Gate::define('accessMcp', fn (TestUser $user, string $server): bool => $server === 'default');

        $this->actingAs(new TestUser(2))->get('/oauth/authorize?resource='.urlencode(url('/mcp/ops')))->assertForbidden();
        $this->actingAs(new TestUser(2))->get('/oauth/authorize?resource='.urlencode(url('/mcp')))->assertOk();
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
        /** @var RegisteredRoute $route */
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
