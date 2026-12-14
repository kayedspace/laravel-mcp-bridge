<?php

declare(strict_types=1);

/*
 * An operations call on a host-tenanted application: what it sees, and when
 * a token is refused. Without token binding, isolation rests on the tenancy
 * middleware running before authentication and on every host naming a
 * tenant; with it, a token works only in the tenant it was issued in.
 */

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Doctor\Checkup;
use KayedSpace\McpBridge\Exceptions\TokenCannotBeBound;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Models\TenantRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Tenancy;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantRecordPolicy;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantUser;
use PHPUnit\Framework\AssertionFailedError;

/**
 * The tenancy middleware placed on the ops server the way an application
 * lists it in `servers.ops.middleware`. Patched onto the registered route,
 * because server routes are registered when the provider boots.
 *
 * @param  list<string>  $middleware
 */
function opsMiddleware(array $middleware): void
{
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        if ($route->uri() === 'mcp/ops' && in_array('POST', $route->methods(), true)) {
            $own = array_values(array_filter(
                (array) ($route->getAction()['middleware'] ?? []),
                fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'Laravel\\Mcp\\'),
            ));

            $route->setAction([...$route->getAction(), 'middleware' => [...$own, ...$middleware]]);
            $route->computedMiddleware = null;
        }
    }
}

/** @return array<string, mixed> */
function opsCall(string $host, string $token, string $method, array $params = [], ?string $name = null, int $status = 200): array
{
    $headers = [
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => $method,
        'Authorization' => "Bearer {$token}",
    ];

    if ($name !== null) {
        $headers['Mcp-Name'] = $name;
    }

    // Each request authenticates afresh, as it would in production.
    auth()->forgetGuards();

    $response = test()->postJson("http://{$host}/mcp/ops", [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => [...$params, '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => [],
            'io.modelcontextprotocol/clientInfo' => ['name' => 'pest', 'version' => '1.0.0'],
        ]],
    ], $headers);

    $response->assertStatus($status);

    return $response->json() ?? [];
}

/** @return array<string, mixed> */
function listRecords(string $host, string $token, int $status = 200): array
{
    $body = opsCall($host, $token, 'tools/call', ['name' => 'list_tenant_records', 'arguments' => []], 'list_tenant_records', $status);

    return $body['result']['structuredContent']['data'] ?? [];
}

/** Turn token binding on, the way an application does: bind the contract. */
function bindTokens(): void
{
    app()->bind(ResolvesTenant::class, TenantResolver::class);
    auth()->forgetGuards();
}

/** A token issued from inside a tenant, the way a panel there would issue it. */
function tokenIn(string $tenant, TenantUser $user): string
{
    Tenancy::$current = $tenant;

    try {
        return $user->createMcpToken('Claude', ['ops:read'])->plainText;
    } finally {
        Tenancy::$current = null;
    }
}

beforeEach(function (): void {
    Schema::create('tenant_users', function (Blueprint $table): void {
        $table->id();
        $table->string('tenant_id');
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->boolean('is_admin')->default(false);
        $table->json('permissions')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('tenant_records', function (Blueprint $table): void {
        $table->id();
        $table->string('tenant_id');
        $table->string('title');
        $table->timestamps();
    });

    createTokensTable();
    createAuditTable();

    DB::table('tenant_records')->insert([
        ['tenant_id' => 'a', 'title' => 'a1'],
        ['tenant_id' => 'a', 'title' => 'a2'],
        ['tenant_id' => 'b', 'title' => 'b1'],
    ]);

    $this->adminA = TenantUser::query()->create([
        'tenant_id' => 'a', 'name' => 'Admin A', 'email' => 'a@example.com', 'password' => 'x',
        'is_admin' => true, 'permissions' => ['view records'],
    ]);
    $this->staffA = TenantUser::query()->create([
        'tenant_id' => 'a', 'name' => 'Staff A', 'email' => 's@example.com', 'password' => 'x',
        'is_admin' => false, 'permissions' => ['view records'],
    ]);

    // Issued while binding is off, so these carry no tenant.
    $this->tokenA = $this->adminA->createMcpToken('Claude', ['ops:read'])->plainText;
    $this->staffToken = $this->staffA->createMcpToken('Claude', ['ops:read'])->plainText;

    // The package's own token guard, over the tenant-scoped user model.
    config()->set('auth.providers.tenant_users', ['driver' => 'eloquent', 'model' => TenantUser::class]);
    config()->set('auth.guards.mcp-bridge', ['driver' => 'mcp-bridge', 'provider' => 'tenant_users']);
    auth()->forgetGuards();

    // spatie/laravel-permission's Gate::before, in behaviour: a string first
    // argument that is not a class is taken as a guard name.
    Gate::before(function ($user, string $ability, array &$args = []) {
        if (is_string($args[0] ?? null) && ! class_exists($args[0])) {
            $guard = array_shift($args);
        }

        if (method_exists($user, 'checkPermissionTo')) {
            return $user->checkPermissionTo($ability, $guard ?? null) ?: null;
        }

        return null;
    });

    $GLOBALS['tenancyAccessArguments'] = [];
    Gate::define('accessMcp', function (TenantUser $user, string $server): bool {
        $GLOBALS['tenancyAccessArguments'][] = $server;

        return $server !== 'ops' || $user->is_admin;
    });

    Gate::policy(TenantRecord::class, TenantRecordPolicy::class);

    config()->set('mcp-bridge.sources.action.enabled', true);
    config()->set('mcp-bridge.sources.action.paths', [__DIR__.'/../Fixtures/Tenancy/Actions']);
    config()->set('mcp-bridge.sources.model.enabled', true);
    config()->set('mcp-bridge.sources.model.paths', [__DIR__.'/../Fixtures/Tenancy/Models']);

    $compiled = app(ManifestCompiler::class)->compile();
    app(ManifestRepository::class)->write($compiled->definitions);

    expect($compiled->names())->toContain('list_tenant_records', 'model_list_tenant_records');
});

describe('tenancy by address', function (): void {
    it('runs an ops action inside the tenant the endpoint middleware identified, as the token holder', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        expect(listRecords('a.test', $this->tokenA))->toMatchArray([
            'tenant' => 'a',
            'titles' => ['a1', 'a2'],
            'actor' => $this->adminA->id,
            'default_guard' => 'mcp-bridge',
            'audit_user' => $this->adminA->id,
        ]);

        $audit = DB::table('mcp_bridge_audit')->latest('id')->first();

        expect($audit->tool)->toBe('list_tenant_records')
            ->and($audit->server)->toBe('ops')
            ->and((string) $audit->actor_id)->toBe((string) $this->adminA->id)
            ->and($audit->outcome)->toBe('allowed');
    });

    it('serves a model tool through its policy inside the tenant', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        $body = opsCall('a.test', $this->tokenA, 'tools/call', ['name' => 'model_list_tenant_records', 'arguments' => []], 'model_list_tenant_records');

        expect(array_column($body['result']['structuredContent']['data'], 'title'))->toBe(['a1', 'a2']);
    });

    it('refuses a token at another tenant address, because the guard reads its owner through the scoped model', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        $this->assertTokenRefusedAt('b.test', $this->tokenA, 'ops');

        // Refused before markUsed(): the foreign attempt leaves no trace.
        expect(McpToken::query()->whereMorphedTo('tokenable', $this->adminA)->sole()->last_used_at)->toBeNull();
    });

    it('refuses people the application has not turned on through the accessMcp gate, with the server key', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        $listed = opsCall('a.test', $this->staffToken, 'tools/list');
        // A tool the caller cannot see is answered as one that does not exist.
        $called = opsCall('a.test', $this->staffToken, 'tools/call', ['name' => 'list_tenant_records', 'arguments' => []], 'list_tenant_records');

        expect(array_column($listed['result']['tools'], 'name'))->not->toContain('list_tenant_records', 'model_list_tenant_records')
            ->and($called['result']['isError'])->toBeTrue()
            ->and($called['result']['content'][0]['text'])->toContain('No tool named [list_tenant_records] is available to you')
            ->and(array_values(array_unique($GLOBALS['tenancyAccessArguments'])))->toBe(['ops']);
    });

    it('maps #[McpAbility] to a permission name through the Gate, as spatie/laravel-permission answers it', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        $this->adminA->forceFill(['permissions' => []])->save();

        $listed = opsCall('a.test', $this->tokenA, 'tools/list');
        $called = opsCall('a.test', $this->tokenA, 'tools/call', ['name' => 'list_tenant_records', 'arguments' => []], 'list_tenant_records');

        expect(array_column($listed['result']['tools'], 'name'))->not->toContain('list_tenant_records')
            ->and($called['result']['content'][0]['text'])->toContain('No tool named [list_tenant_records] is available to you');
    });

    it('initialises no tenant outside HTTP, binding or not, which is what execution.middleware is for', function (): void {
        bindTokens();

        $token = McpToken::query()->whereMorphedTo('tokenable', $this->adminA)->sole();

        $result = app(ToolRunner::class)->run(new ToolCall(
            definition: app(ManifestRepository::class)->find('list_tenant_records'),
            arguments: [],
            actor: $this->adminA->withMcpToken($token),
            requestId: 'console',
        ));

        expect($result->structured['data']['tenant'])->toBe('none')
            ->and($result->structured['data']['titles'])->toBe(['a1', 'a2', 'b1']);
    });
});

describe('token binding', function (): void {
    it('records the tenant a token is issued in, and refuses to issue one where there is none', function (): void {
        bindTokens();

        tokenIn('a', $this->adminA);

        expect(McpToken::query()->latest('id')->first()->binding)->toBe('a')
            ->and(fn () => $this->adminA->createMcpToken('Claude', ['ops:read']))->toThrow(TokenCannotBeBound::class);
    });

    // Binding is opt-in. These two pin what the guide warns of without it,
    // so the warning stays true and the reason to bind stays visible.
    it('lets an unbound token through on a host that identifies no tenant, where it sees every tenant', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        expect(listRecords('central.test', $this->tokenA))
            ->toMatchArray(['tenant' => 'none', 'titles' => ['a1', 'a2', 'b1']]);
    });

    it('lets an unbound token read the tenant the host names when tenancy runs after auth', function (): void {
        opsMiddleware(['auth:mcp-bridge', Tenancy::class, 'throttle:mcp-ops']);

        expect(listRecords('b.test', $this->tokenA))
            ->toMatchArray(['tenant' => 'b', 'titles' => ['b1']]);
    });

    it('serves a bound token in its own tenant', function (): void {
        bindTokens();
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        expect(listRecords('a.test', tokenIn('a', $this->adminA))['titles'])->toBe(['a1', 'a2']);
    });

    it('refuses a bound token on a host that identifies no tenant, where the scope would let it see every tenant', function (): void {
        bindTokens();
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        $token = tokenIn('a', $this->adminA);

        $this->assertTokenRefusedAt('central.test', $token, 'ops');

        expect(McpToken::findByPlainText($token)?->last_used_at)->toBeNull();
    });

    it('refuses a bound token when tenancy runs after auth, rather than letting it read the tenant the host names', function (): void {
        bindTokens();
        opsMiddleware(['auth:mcp-bridge', Tenancy::class, 'throttle:mcp-ops']);

        $token = tokenIn('a', $this->adminA);

        // No tenant is known yet when the guard asks, so the wrong order
        // refuses everywhere instead of crossing tenants quietly.
        $this->assertTokenRefusedAt('b.test', $token, 'ops')
            ->assertTokenRefusedAt('a.test', $token, 'ops');
    });

    it('refuses a token issued before binding was on', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);
        bindTokens();

        $this->assertTokenRefusedAt('a.test', $this->tokenA, 'ops');
    });

    it('refuses a bound token once nothing resolves tenants, so dropping the binding does not drop the check', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);
        bindTokens();
        $token = tokenIn('a', $this->adminA);

        app()->offsetUnset(ResolvesTenant::class);

        $this->assertTokenRefusedAt('a.test', $token, 'ops');
    });

    it('compares an integer tenant key with the stored string', function (): void {
        bindTokens();
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);
        TenantResolver::$answer = 7;

        $token = $this->adminA->createMcpToken('Claude', ['ops:read'])->plainText;

        expect(McpToken::findByPlainText($token)?->binding)->toBe('7')
            ->and(listRecords('a.test', $token)['titles'])->toBe(['a1', 'a2']);
    });

    it('refuses a binding asked for while binding is off', function (): void {
        expect(fn () => McpToken::issue($this->adminA, 'Claude', ['ops:read'], binding: 'a'))
            ->toThrow(TokenCannotBeBound::class);
    });

    it('issues and serves tokens while binding is off on a table without the column, under strict attribute access', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);
        Schema::table('mcp_bridge_tokens', fn (Blueprint $table) => $table->dropColumn('binding'));
        Model::preventAccessingMissingAttributes();

        try {
            $token = $this->adminA->createMcpToken('Claude', ['ops:read'])->plainText;

            expect(listRecords('a.test', $token)['titles'])->toBe(['a1', 'a2']);

            $this->artisan('mcp-bridge:tokens')->assertSuccessful();
        } finally {
            Model::preventAccessingMissingAttributes(false);
        }
    });

    it('fails the assertion when the token gets through', function (): void {
        opsMiddleware([Tenancy::class, 'auth:mcp-bridge', 'throttle:mcp-ops']);

        expect(fn () => $this->assertTokenRefusedAt('a.test', $this->tokenA, 'ops'))
            ->toThrow(AssertionFailedError::class, 'was not refused at [a.test/mcp/ops]')
            ->and(fn () => $this->assertTokenRefusedAt('b.test', $this->tokenA, 'opps'))
            ->toThrow(AssertionFailedError::class, 'No server [opps]');
    });
});

describe('commands', function (): void {
    beforeEach(function (): void {
        config()->set('auth.providers.users.model', TenantUser::class);
        auth()->forgetGuards();
    });

    it('issues a token bound to the tenant named on the command line', function (): void {
        bindTokens();

        $this->artisan("mcp-bridge:token {$this->adminA->id} --scopes=ops:read --binding=a")
            ->expectsOutputToContain('Bound to')
            ->assertSuccessful();

        expect(McpToken::query()->latest('id')->first()->binding)->toBe('a');
    });

    it('refuses to issue a token that could never authenticate', function (): void {
        bindTokens();

        $this->artisan("mcp-bridge:token {$this->adminA->id} --scopes=ops:read")
            ->expectsOutputToContain('identifies no tenant')
            ->assertFailed();

        app()->offsetUnset(ResolvesTenant::class);

        $this->artisan("mcp-bridge:token {$this->adminA->id} --scopes=ops:read --binding=a")
            ->expectsOutputToContain('Token binding is off')
            ->assertFailed();

        expect(McpToken::query()->count())->toBe(2);
    });

    it('lists the binding beside each token while any token has one', function (): void {
        $this->artisan('mcp-bridge:tokens')->doesntExpectOutputToContain('Binding')->assertSuccessful();

        bindTokens();
        tokenIn('b', $this->staffA);

        $this->artisan('mcp-bridge:tokens')
            ->expectsOutputToContain('Binding')
            ->assertSuccessful();
    });
});

it('reports a missing binding column only while binding is on', function (): void {
    expect(app(Checkup::class)->tokenBinding())->toBeNull();

    bindTokens();

    expect(app(Checkup::class)->tokenBinding()?->ok)->toBeTrue();

    Schema::table('mcp_bridge_tokens', fn (Blueprint $table) => $table->dropColumn('binding'));

    $check = app(Checkup::class)->tokenBinding();

    expect($check?->ok)->toBeFalse()
        ->and($check?->detail)->toContain('run migrate');
});
