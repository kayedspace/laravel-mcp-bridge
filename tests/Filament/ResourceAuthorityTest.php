<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Contracts\AuthorizesTools;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\LedgerResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\StaffOrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TenantMember;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;

/** @param list<string> $scopes */
function staffMember(bool $staff = true, bool $panelAccess = true, array $scopes = ['panel:read', 'panel:write']): PanelUser
{
    $user = PanelUser::query()->create([
        'name' => $staff ? 'Staff' : 'Customer',
        'email' => uniqid('person').'@example.com',
        'password' => 'x',
        'is_admin' => $staff,
        'panel_access' => $panelAccess,
    ]);

    return $user->withMcpToken($user->createMcpToken('agent', $scopes)->accessToken);
}

/** A policy written for the customers of an API, with no answer for staff. */
function customerPolicy(): void
{
    Gate::policy(Order::class, get_class(new class
    {
        public function viewAny(PanelUser $user): bool
        {
            return false;
        }

        public function create(PanelUser $user): bool
        {
            return false;
        }
    }));
}

beforeEach(function (): void {
    if (! class_exists(Panel::class)) {
        $this->markTestSkipped('filament/filament is not installed');
    }

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->boolean('is_admin')->default(false);
        $table->boolean('panel_access')->default(true);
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

    createTokensTable();
    createAuditTable();

    config()->set('auth.providers.users.model', PanelUser::class);
    app(PanelRegistry::class)->register(
        Panel::make()->id('staff')->path('staff')->resources([StaffOrderResource::class, LedgerResource::class]),
    );

    config()->set('mcp-bridge.sources.filament.enabled', true);
    config()->set('mcp-bridge.sources.filament.panel', 'staff');
    config()->set('mcp-bridge.sources.filament.expose', 'all');
    config()->set('mcp-bridge.sources.filament.authority', 'resource');
    config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);

    // What `auth:mcp-bridge` does to an MCP request.
    Auth::shouldUse('mcp-bridge');
    customerPolicy();
    StaffOrderResource::$throws = false;
});

it('lists and runs, for staff the resource lets in, what the model policy denies them', function (): void {
    $staff = staffMember();
    $order = Order::query()->create(['user_id' => $staff->id, 'title' => 'Printer']);
    $gate = app(AuthorizesTools::class);

    expect($this->mcpTool('filament_list_staff_orders')->authority->abilities)->toBe([FilamentExecutor::ACCESS.','.StaffOrderResource::class])
        ->and($this->mcpTool('filament_touch_staff_order')->authority->abilities)->toBe([FilamentExecutor::ACCESS.','.StaffOrderResource::class])
        ->and($this->mcpTool('filament_create_staff_order')->authority->abilities)->toBe([FilamentExecutor::CREATE.','.StaffOrderResource::class])
        ->and($gate->visible($this->mcpTool('filament_list_staff_orders'), $staff))->toBeTrue()
        ->and($gate->visible($this->mcpTool('filament_touch_staff_order'), $staff))->toBeTrue()
        ->and($gate->visible($this->mcpTool('filament_create_staff_order'), $staff))->toBeTrue()
        ->and($this->callMcpTool('filament_list_staff_orders', [], $staff)->structured['data'][0]['title'] ?? null)->toBe('Printer')
        ->and($this->callMcpTool('filament_touch_staff_order', ['id' => $order->id], $staff)->isError)->toBeFalse()
        ->and($order->fresh()?->status)->toBe('touched');
});

it('neither lists nor runs anything for a person the resource keeps out', function (): void {
    $customer = staffMember(staff: false);
    $order = Order::query()->create(['user_id' => $customer->id, 'title' => 'Printer']);
    $gate = app(AuthorizesTools::class);

    expect($gate->visible($this->mcpTool('filament_list_staff_orders'), $customer))->toBeFalse()
        ->and($gate->visible($this->mcpTool('filament_touch_staff_order'), $customer))->toBeFalse()
        ->and($this->callMcpTool('filament_list_staff_orders', [], $customer)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
        ->and($this->callMcpTool('filament_touch_staff_order', ['id' => $order->id], $customer)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
        ->and($order->fresh()?->status)->toBe('draft');
});

it('asks the resource inside its own panel when that panel is a later one of a list', function (): void {
    config()->set('mcp-bridge.sources.filament.panel', ['admin', 'staff']);

    $staff = staffMember();
    Order::query()->create(['user_id' => $staff->id, 'title' => 'Printer']);
    $gate = app(AuthorizesTools::class);
    $list = $this->mcpTool('filament_list_staff_staff_orders');

    expect($list->target->toArray()['panel'])->toBe('staff')
        ->and($list->authority->abilities)->toBe([FilamentExecutor::ACCESS.','.StaffOrderResource::class])
        ->and($gate->visible($list, $staff))->toBeTrue()
        ->and($gate->visible($list, staffMember(staff: false)))->toBeFalse()
        ->and($this->callMcpTool('filament_list_staff_staff_orders', [], $staff)->structured['data'][0]['title'] ?? null)->toBe('Printer');
});

it('asks a resource two panels serve inside the panel each tool is served through', function (): void {
    app(PanelRegistry::class)->register(Panel::make()->id('night')->path('night')->resources([StaffOrderResource::class]));
    config()->set('mcp-bridge.sources.filament.panel', ['staff', 'night']);

    $staff = staffMember();
    $gate = app(AuthorizesTools::class);
    $night = $this->mcpTool('filament_list_night_orders');

    expect($night->candidateId)->toBe('filament:'.StaffOrderResource::class.'@night:list')
        ->and($night->authority->abilities)->toBe([FilamentExecutor::ACCESS.','.StaffOrderResource::class]);

    StaffOrderResource::$askedIn = [];
    expect($gate->visible($night, $staff))->toBeTrue()
        ->and(array_unique(StaffOrderResource::$askedIn))->toBe(['night']);

    StaffOrderResource::$askedIn = [];
    expect($gate->visible($this->mcpTool('filament_list_staff_orders'), $staff))->toBeTrue()
        ->and(array_unique(StaffOrderResource::$askedIn))->toBe(['staff']);
});

it('hides everything from a person the panel itself keeps out', function (): void {
    $outsider = staffMember(panelAccess: false);

    expect(app(AuthorizesTools::class)->visible($this->mcpTool('filament_list_staff_orders'), $outsider))->toBeFalse();
});

it('asks the model policy under the default, so the same staff are shown nothing', function (string $authority): void {
    config()->set('mcp-bridge.sources.filament.authority', $authority);

    expect($this->mcpTool('filament_list_staff_orders')->authority->abilities)->toBe(['viewAny,'.Order::class])
        ->and(app(AuthorizesTools::class)->visible($this->mcpTool('filament_list_staff_orders'), staffMember()))->toBeFalse();
})->with(['policy', 'Resource', 'resources']);

it('takes an entry\'s own abilities over the resource', function (): void {
    Gate::define('view-ledger', fn (): bool => true);
    config()->set('mcp-bridge.sources.filament.resources', [StaffOrderResource::class => ['abilities' => ['view-ledger']]]);

    expect($this->mcpTool('filament_list_staff_orders')->authority->abilities)->toBe(['view-ledger'])
        ->and(app(AuthorizesTools::class)->visible($this->mcpTool('filament_list_staff_orders'), staffMember(staff: false)))->toBeTrue();
});

it('refuses a resource that answers for nobody, neither by its policy nor by an override', function (): void {
    Gate::policy(Order::class, get_class(new class {}));

    expect($this->mcpTools()->names())->not->toContain('filament_list_ledgers', 'filament_create_ledger')
        ->and($this->mcpTools()->names())->toContain('filament_list_staff_orders')
        ->and($this->mcpTools()->refusals['filament:'.LedgerResource::class.':list'][0]->message)
        ->toContain('takes its authority from the resource, which has no answer of its own for [viewAny]')
        ->toContain('give the entry its own abilities');
});

it('hides the tool and reports when the resource cannot answer, and the list still answers', function (): void {
    Exceptions::fake();
    $tool = $this->mcpTool('filament_list_staff_orders');
    StaffOrderResource::$throws = true;

    expect(app(AuthorizesTools::class)->visible($tool, staffMember()))->toBeFalse();

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'The permission store is down.');
});

it('puts the guards and the panel back as it found them after listing', function (): void {
    $panel = Filament::getCurrentPanel();
    $signedIn = staffMember(staff: false);
    Auth::guard('web')->setUser($signedIn);

    app(AuthorizesTools::class)->visible($this->mcpTool('filament_list_staff_orders'), staffMember());

    expect(Auth::getDefaultDriver())->toBe('mcp-bridge')
        ->and(Auth::guard('web')->user())->toBe($signedIn)
        ->and(Auth::guard('mcp-bridge')->hasUser())->toBeFalse()
        ->and(Filament::getCurrentPanel())->toBe($panel);
});

describe('a panel that scopes records to a tenant', function (): void {
    /** Someone whose own account is the one tenant they belong to, with a token issued in it. */
    function tenantMember(string $name): TenantMember
    {
        $user = TenantMember::query()->create(['name' => $name, 'email' => "{$name}@example.com", 'password' => 'x', 'is_admin' => true, 'panel_access' => true]);
        TenantResolver::$answer = $user->id;

        return $user->withMcpToken($user->createMcpToken('agent', ['panel:read', 'panel:write'])->accessToken);
    }

    beforeEach(function (): void {
        // The slug a URL would carry is the email, so a tenant found here
        // was found by its key.
        $this->teams = Panel::make()->id('teams')->path('teams')
            ->tenant(PanelUser::class, slugAttribute: 'email', ownershipRelationship: 'user')
            ->resources([StaffOrderResource::class]);
        app(PanelRegistry::class)->register($this->teams);
        app()->bind(ResolvesTenant::class, TenantResolver::class);
        config()->set('mcp-bridge.sources.filament.panel', ['teams' => ['tenancy' => true]]);

        $this->other = tenantMember('other');
        $this->member = tenantMember('member');
        $this->theirs = Order::query()->create(['user_id' => $this->other->id, 'title' => 'Theirs']);
        $this->mine = Order::query()->create(['user_id' => $this->member->id, 'title' => 'Mine']);
    });

    afterEach(function (): void {
        TenantResolver::$answer = null;
        // The scope Filament registered names this test's panel, and the next test registers its own.
        Order::clearBootedModels();
    });

    it('stays refused until the panel\'s entry switches tenancy on, with a resolver bound and no subscription to check', function (): void {
        $refusal = function (): string {
            $this->refreshMcpTools();

            return $this->mcpTools()->refusals['filament:'.StaffOrderResource::class.':list'][0]->message;
        };

        // Neither a typo nor the source's own settings switch it on.
        config()->set('mcp-bridge.sources.filament.panel', ['teams' => ['tenancy' => 'yes']]);
        config()->set('mcp-bridge.sources.filament.tenancy', true);
        expect($refusal())->toContain('a tool call has no tenant to scope them to');

        config()->set('mcp-bridge.sources.filament.panel', ['teams' => ['tenancy' => true]]);
        app()->offsetUnset(ResolvesTenant::class);
        expect($refusal())->toContain('nothing is bound to '.ResolvesTenant::class);

        app()->bind(ResolvesTenant::class, TenantResolver::class);
        $this->teams->requiresTenantSubscription();
        expect($refusal())->toContain('requires a tenant subscription');
    });

    it('reads, changes, searches and creates only inside the tenant the request belongs to', function (): void {
        $list = $this->callMcpTool('filament_list_orders', [], $this->member);
        $search = $this->callMcpTool('filament_link_order', ['id' => $this->mine->id, 'options_for' => 'other', 'search' => ''], $this->member);
        $this->callMcpTool('filament_create_order', ['title' => 'New', 'user_id' => $this->other->id], $this->member);

        expect(array_column($list->structured['data'] ?? [], 'title'))->toBe(['Mine'])
            ->and($this->callMcpTool('filament_get_order', ['id' => $this->mine->id], $this->member)->isError)->toBeFalse()
            ->and($this->callMcpTool('filament_get_order', ['id' => $this->theirs->id], $this->member)->isError)->toBeTrue()
            ->and($this->callMcpTool('filament_touch_order', ['id' => $this->theirs->id], $this->member)->isError)->toBeTrue()
            ->and($this->theirs->fresh()?->status)->toBe('draft')
            ->and(array_column($search->structured['data']['options'] ?? [], 'label'))->toBe(['Mine'])
            // Whatever the agent typed, a new record is its tenant's.
            ->and(Order::query()->where('title', 'New')->value('user_id'))->toBe($this->member->id)
            ->and(Filament::getTenant())->toBeNull();
    });

    it('keeps out a call whose request belongs to another tenant, to none, or to one that does not exist', function (int|string|null $tenant): void {
        TenantResolver::$answer = $tenant === 'other' ? $this->other->id : $tenant;
        $list = $this->mcpTool('filament_list_orders');
        // A key that is not one is refused before any query, which PostgreSQL would answer with an error.
        DB::enableQueryLog();

        expect(app(AuthorizesTools::class)->visible($list, $this->member))->toBeFalse()
            ->and($this->callMcpTool('filament_list_orders', [], $this->member)->isError)->toBeTrue()
            ->and($this->callMcpTool('filament_touch_order', ['id' => $this->mine->id], $this->member)->isError)->toBeTrue()
            ->and(collect(DB::getQueryLog())->pluck('bindings')->flatten()->contains('member@example.com'))->toBeFalse()
            ->and($this->mine->fresh()?->status)->toBe('draft');
    })->with(['other', null, 9999, 'member@example.com']);

    it('lists and runs a tool with abilities of its own only inside a tenant the person belongs to', function (): void {
        // No resource is asked here, so it is the panel's door alone that keeps the list.
        Gate::define('see-orders', fn (): bool => true);
        config()->set('mcp-bridge.sources.filament.panel', ['teams' => ['tenancy' => true, 'expose' => 'listed']]);
        config()->set('mcp-bridge.sources.filament.resources', [StaffOrderResource::class => ['scopes' => ['panel:read'], 'abilities' => ['see-orders']]]);
        $list = $this->mcpTool('filament_list_orders');
        $gate = app(AuthorizesTools::class);
        $titles = fn (): array => array_column($this->callMcpTool('filament_list_orders', [], $this->member)->structured['data'] ?? [], 'title');

        expect($gate->visible($list, $this->member))->toBeTrue()->and($titles())->toBe(['Mine']);

        foreach ([$this->other->id, 9999] as $tenant) {
            TenantResolver::$answer = $tenant;

            expect($gate->visible($list, $this->member))->toBeFalse()->and($titles())->toBe([]);
        }

        // Back in their own tenant, the answer for another one was not remembered over it.
        TenantResolver::$answer = $this->member->id;

        expect($gate->visible($list, $this->member))->toBeTrue()->and($titles())->toBe(['Mine']);
    });

    it('looks the tenant up once for all the tools it lists, and again for every call', function (): void {
        $gate = app(AuthorizesTools::class);
        $tools = $this->mcpTools()->definitions;
        $lookups = function (Closure $work): int {
            DB::flushQueryLog();
            $work();

            return count(array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'from "users"')));
        };
        DB::enableQueryLog();

        $listed = $lookups(fn () => expect(count(array_filter($tools, fn (ToolDefinition $tool): bool => $gate->visible($tool, $this->member))))->toBeGreaterThan(3));
        $call = fn (): int => $lookups(fn () => expect($this->callMcpTool('filament_list_orders', [], $this->member)->isError)->toBeFalse());

        expect($listed)->toBe(1)
            ->and($call())->toBeGreaterThan(0)
            ->and($call())->toBe($call());

        // Gone since the list was read, by the person it was read for.
        PanelUser::query()->whereKey($this->member->id)->delete();

        expect($this->callMcpTool('filament_list_orders', [], $this->member)->isError)->toBeTrue();
    });

    it('keeps out someone who belongs to no tenant at all, and puts the tenant back when a call throws', function (): void {
        $outsider = staffMember();
        TenantResolver::$answer = $this->member->id;
        Filament::setTenant($this->other, isQuiet: true);

        expect($this->callMcpTool('filament_list_orders', [], $outsider)->isError)->toBeTrue();

        StaffOrderResource::$throws = true;
        Exceptions::fake();

        expect($this->callMcpTool('filament_list_orders', [], $this->member)->isError)->toBeTrue()
            ->and(Filament::getTenant()?->is($this->other))->toBeTrue();
    });
});
