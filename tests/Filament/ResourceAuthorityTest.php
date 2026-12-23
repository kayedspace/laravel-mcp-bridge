<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Contracts\AuthorizesTools;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\LedgerResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\StaffOrderResource;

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
