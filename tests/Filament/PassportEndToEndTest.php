<?php

declare(strict_types=1);

/*
 * The path a Passport 13 application takes from end to end: a real access
 * token, signed and stored by Passport, for a staff account keyed by UUID,
 * sent to the ops server behind auth:mcp-bridge,api on a host-tenanted
 * application, where the Filament tools it lists follow the token's scopes.
 */

use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use KayedSpace\McpBridge\Contracts\GrantsMcpScopes;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\UuidStaff;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Tenancy;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;

/** @param array<string, mixed> $params */
function passportOps(string $host, string $token, string $method, array $params = []): TestResponse
{
    // Each request authenticates afresh, as it would in production.
    auth()->forgetGuards();

    return test()->postJson("http://{$host}/mcp/ops", [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => $method,
        'params' => [...$params, '_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => [],
            'io.modelcontextprotocol/clientInfo' => ['name' => 'pest', 'version' => '1.0.0'],
        ]],
    ], array_filter([
        'MCP-Protocol-Version' => '2026-07-28',
        'Mcp-Method' => $method,
        'Mcp-Name' => $params['name'] ?? null,
        'Authorization' => "Bearer {$token}",
    ]));
}

/** @return list<string> */
function passportToolNames(string $host, string $token): array
{
    return array_column(passportOps($host, $token, 'tools/list')->assertOk()->json('result.tools') ?? [], 'name');
}

beforeEach(function (): void {
    if (! class_exists(Panel::class)) {
        $this->markTestSkipped('filament/filament is not installed');
    }

    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $private);
    config([
        'passport.private_key' => $private,
        'passport.public_key' => openssl_pkey_get_details($key)['key'],
    ]);
    app()->register(PassportServiceProvider::class);
    Passport::tokensCan(['mcp:use' => 'Use MCP server', 'panel:read' => 'Read the panel', 'panel:write' => 'Change the panel']);

    Schema::create('uuid_staff', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('tenant_id');
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->boolean('is_admin')->default(true);
        $table->rememberToken();
        $table->timestamps();
    });
    Schema::create('orders', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('user_id');
        $table->string('title');
        $table->string('status')->default('draft');
        $table->string('headline')->nullable();
        $table->boolean('hidden')->default(false);
        $table->timestamps();
    });
    // Passport's own tables, with the user key a UUID, as Passport documents for one.
    Schema::create('oauth_clients', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->nullableMorphs('owner');
        $table->string('name');
        $table->string('secret')->nullable();
        $table->string('provider')->nullable();
        $table->text('redirect_uris');
        $table->text('grant_types');
        $table->boolean('revoked');
        $table->timestamps();
    });
    Schema::create('oauth_access_tokens', function (Blueprint $table): void {
        $table->char('id', 80)->primary();
        $table->foreignUuid('user_id')->nullable()->index();
        $table->foreignUuid('client_id');
        $table->string('name')->nullable();
        $table->text('scopes')->nullable();
        $table->boolean('revoked');
        $table->timestamps();
        $table->dateTime('expires_at')->nullable();
    });
    createTokensTable();
    createAuditTable();

    config([
        'auth.providers.users.model' => UuidStaff::class,
        'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
        'mcp-bridge.security.guards' => ['mcp-bridge', 'api'],
        'mcp-bridge.sources.filament.enabled' => true,
        'mcp-bridge.sources.filament.panel' => 'desk',
        'mcp-bridge.sources.filament.resources' => [OrderResource::class => ['scopes' => ['panel:read'], 'abilities' => ['see-orders']]],
        'mcp-bridge.sources.filament.actions' => [OrderResource::class => ['edit:publish' => ['scopes' => ['panel:write'], 'abilities' => ['see-orders']]]],
    ]);
    app(ClientRepository::class)->createPersonalAccessGrantClient('Agents', 'users');

    app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class]));
    Gate::define('see-orders', fn (UuidStaff $staff): bool => $staff->is_admin);
    Gate::policy(Order::class, get_class(new class
    {
        public function viewAny(): bool
        {
            return true;
        }

        public function view(): bool
        {
            return true;
        }
    }));

    // The ops server as a Passport application lists it in
    // servers.ops.middleware: tenancy first, then either guard's token.
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        /** @var Route $route */
        if ($route->uri() === 'mcp/ops' && in_array('POST', $route->methods(), true)) {
            $own = array_values(array_filter((array) ($route->getAction()['middleware'] ?? []), fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'Laravel\\Mcp\\')));
            $route->setAction([...$route->getAction(), 'middleware' => [...$own, Tenancy::class, 'auth:mcp-bridge,api']]);
            $route->computedMiddleware = null;
        }
    }

    app(ManifestRepository::class)->write(app(ManifestCompiler::class)->compile()->definitions);

    $this->staff = UuidStaff::query()->create(['tenant_id' => 'a', 'name' => 'Huda', 'email' => 'huda@example.com', 'password' => 'x']);
    $this->reader = $this->staff->createToken('Claude', ['panel:read'])->accessToken;
    $this->writer = $this->staff->createToken('Claude', ['panel:read', 'panel:write'])->accessToken;
});

afterEach(function (): void {
    Tenancy::$current = null;
});

it('lists the Filament tools a real Passport token\'s scopes reach, for an account keyed by UUID', function (): void {
    expect(passportToolNames('a.test', $this->reader))->toContain('filament_list_orders', 'filament_get_order')->not->toContain('filament_publish_order')
        ->and(passportToolNames('a.test', $this->writer))->toContain('filament_list_orders', 'filament_get_order', 'filament_publish_order');

    $this->staff->forceFill(['is_admin' => false])->save();

    expect(passportToolNames('a.test', $this->writer))->not->toContain('filament_list_orders', 'filament_publish_order');
});

it('lists them by the person\'s level for a token holding only mcp:use, as laravel/mcp\'s OAuth flow issues it', function (): void {
    $oauth = $this->staff->createToken('Claude.ai', ['mcp:use'])->accessToken;
    $level = ['panel:read'];
    app()->instance(GrantsMcpScopes::class, new class($level) implements GrantsMcpScopes
    {
        /** @param list<string> $level */
        public function __construct(public array &$level) {}

        public function for(Authenticatable $user, string $server): array
        {
            return $this->level;
        }
    });

    expect(passportToolNames('a.test', $oauth))->toContain('filament_list_orders')->not->toContain('filament_publish_order');

    $level[] = 'panel:write';

    expect(passportToolNames('a.test', $oauth))->toContain('filament_list_orders', 'filament_publish_order');
});

it('runs one as that account inside its tenant, and audits it under the UUID', function (): void {
    Order::query()->create(['user_id' => 1, 'title' => 'Printer']);

    $result = passportOps('a.test', $this->reader, 'tools/call', ['name' => 'filament_list_orders', 'arguments' => []])->assertOk();

    expect(array_column($result->json('result.structuredContent.data') ?? [], 'title'))->toBe(['Printer'])
        ->and(DB::table('mcp_bridge_audit')->latest('id')->value('actor_id'))->toBe($this->staff->id);
});

it('refuses the token at another tenant\'s host, where its account is not found', function (): void {
    $this->assertTokenRefusedAt('b.test', $this->writer, 'ops');

    expect(passportToolNames('a.test', $this->writer))->toContain('filament_publish_order');
});
