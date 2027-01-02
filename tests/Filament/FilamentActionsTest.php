<?php

declare(strict_types=1);

use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Events\ActionCalled;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Support\Facades\FilamentTimezone;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Audit\Redactor;
use KayedSpace\McpBridge\Contracts\AuthorizesTools;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\FilamentActionTarget;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Discovery\FilamentFieldReader;
use KayedSpace\McpBridge\Doctor\Checkup;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\Outcome;
use KayedSpace\McpBridge\Events\ToolCalled;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Lint\Finding;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Schema\JsonSchemaCompiler;
use KayedSpace\McpBridge\Sources\SourceRegistry;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\DeclaredOrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\LedgerResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderNote;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderNoteResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderPolicy;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\EditOrder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ListOrders;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ManageOrderNotes;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\RelationManagers\NotesRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ViewOrder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\UnverifiedPanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Voucher;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource;
use KayedSpace\McpBridge\Uploads\UploadStore;
use Livewire\LivewireManager;
use Livewire\Mechanisms\DataStore;

/** The authority every served action gets here, apart from the resource's read authority. */
const ORDER_AUTHORITY = ['scopes' => ['orders:write'], 'abilities' => ['change-orders']];

/**
 * A panel the order resource belongs to, with its routes, because an action
 * may redirect to one of the resource's pages, and a panel registered after
 * boot has none until they are loaded the way the provider would load them.
 */
function registerDeskPanel(): void
{
    app(PanelRegistry::class)->register(
        Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, LedgerResource::class]),
    );

    require dirname(__DIR__, 2).'/vendor/filament/filament/routes/web.php';
    app('router')->getRoutes()->refreshNameLookups();
}

/** @param array<string, mixed>|null $actions */
function configureOrderActions(?array $actions = null): void
{
    $served = ['edit:publish', 'edit:archive', 'edit:secret', 'edit:halts', 'edit:cancels', 'edit:fails', 'edit:throws', 'edit:slugify', 'view:flag', 'table:rename', 'table:touch', 'table:delete'];

    config()->set('mcp-bridge.sources.filament.enabled', true);
    config()->set('mcp-bridge.sources.filament.panel', 'desk');
    config()->set('mcp-bridge.sources.filament.actions', [
        OrderResource::class => $actions ?? array_fill_keys($served, ORDER_AUTHORITY),
    ]);
}

function registerVouchers(): void
{
    Schema::create('vouchers', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->foreignUuid('parent_id')->nullable();
        $table->string('code');
        $table->timestamps();
        $table->softDeletes();
    });

    app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, VoucherResource::class]));
}

/** @param list<string> $scopes */
function orderAgent(bool $admin = true, array $scopes = ['orders:write']): PanelUser
{
    $user = PanelUser::query()->create([
        'name' => $admin ? 'Admin' : 'Clerk',
        'email' => uniqid('agent').'@example.com',
        'password' => 'x',
        'is_admin' => $admin,
        'panel_access' => true,
    ]);

    return $user->withMcpToken($user->createMcpToken('agent', $scopes)->accessToken);
}

/** @param array<string, mixed> $attributes */
function order(PanelUser $owner, array $attributes = []): Order
{
    return Order::query()->create([...['user_id' => $owner->id, 'title' => 'Order', 'status' => 'draft'], ...$attributes]);
}

/** @return array<string, mixed> */
function answered(ToolResult $result): array
{
    $data = $result->structured['data'] ?? [];

    return is_array($data) ? $data : [];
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
        $table->timestamp('email_verified_at')->nullable();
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

    Schema::create('order_notes', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('order_id');
        $table->foreignId('user_id')->nullable();
        $table->string('body');
        $table->timestamps();
    });

    createTokensTable();
    createAuditTable();

    config()->set('auth.providers.users.model', PanelUser::class);
    Gate::define('change-orders', fn (Authenticatable $user): bool => true);

    registerDeskPanel();
    configureOrderActions();
    EditOrder::$log = [];
});

describe('discovery', function (): void {
    it('names the panel in an action description by the words panel_names gives it', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['scopes' => ['orders:read'], 'abilities' => ['view-orders']]]);
        config()->set('mcp-bridge.sources.filament.panel_names', ['desk' => 'the service desk']);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_publish_order')->description)->toContain('as the edit page in the service desk offers it.');
    });

    it('compiles each listed action as a change tool with its own authority, and nothing it does not list', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['scopes' => ['orders:read'], 'abilities' => ['view-orders']]]);

        $publish = $this->mcpTool('filament_publish_order');

        expect($publish->server)->toBe('ops')
            ->and($publish->safety->readOnly)->toBeFalse()
            ->and($publish->safety->destructive)->toBeFalse()
            ->and($publish->authority->scopes)->toBe(['orders:write'])
            ->and($publish->authority->abilities)->toBe(['change-orders'])
            ->and($publish->target->toArray())->toBe([
                'type' => 'filament_action',
                'resource' => OrderResource::class,
                'panel' => 'desk',
                'page' => 'edit',
                'action' => 'publish',
            ])
            ->and($publish->description)->toContain('Run the "Publish" action on one order, as the edit page in the desk panel offers it.')
            ->and($this->mcpTool('filament_rename_order')->target->toArray()['page'])->toBe('table')
            ->and($this->mcpTool('filament_flag_order')->target->toArray()['page'])->toBe('view');

        // On the edit page and in the table, never listed.
        $this->assertToolMissing('filament_visit_order')
            ->assertToolMissing('filament_purge_order');
    });

    it('names an action for itself, never through the route verbs, so one named show keeps clear of the resource\'s get', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ORDER_AUTHORITY]);
        configureOrderActions(['view:show' => ORDER_AUTHORITY]);

        expect($this->mcpTool('filament_show_order')->candidateId)->toBe('filament:'.OrderResource::class.':view:show')
            ->and($this->mcpTool('filament_get_order')->candidateId)->toBe('filament:'.OrderResource::class.':get');
    });

    it('is refused without both a scope and an ability, and never borrows the resource\'s read authority', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['scopes' => ['orders:read'], 'abilities' => ['view-orders']]]);
        configureOrderActions(['edit:publish' => ['scopes' => ['orders:write']], 'view:flag' => []]);

        $this->assertToolMissing('filament_publish_order')
            ->assertToolMissing('filament_flag_order')
            ->assertToolRefused('filament:'.OrderResource::class.':edit:publish', 'MCP_BRIDGE_SOURCE_REFUSED');
    });

    it('describes the form from its fields, hidden and conditional ones included, and never a Hidden one', function (): void {
        $input = $this->mcpTool('filament_publish_order')->input->fields;

        expect(array_keys($input))->toEqualCanonicalizing(['id', 'headline', 'contact', 'status', 'publish_on', 'notify', 'reason', 'tags', 'tags.*.name', 'idempotency_key'])
            ->and($input['id']->required)->toBeTrue()
            ->and($input['headline']->required)->toBeTrue()
            ->and($input['headline']->max)->toBe(20)
            ->and($input['contact']->format)->toBe('email')
            ->and($input['status']->enum)->toBe(['draft', 'live'])
            ->and($input['status']->required)->toBeTrue()
            ->and($input['publish_on']->format)->toBe('date')
            ->and($input['notify']->type->value)->toBe('boolean')
            // Required when shown, and shown only for some answers.
            ->and($input['reason']->required)->toBeFalse()
            ->and($input['reason']->description)->toContain('only under some conditions')
            ->and($input['tags']->type->value)->toBe('array');
    });

    it('reads each action\'s own form, not the one read before it from the same page', function (): void {
        expect(array_keys($this->mcpTool('filament_slugify_order')->input->fields))->toEqualCanonicalizing(['id', 'name', 'slug', 'idempotency_key'])
            ->and(array_keys(array_filter(
                $this->mcpTool('filament_rename_order')->input->fields,
                fn (Field $field): bool => in_array('filament:form', $field->origin, true),
            )))->toBe(['title']);
    });

    it('marks an action destructive when it asks for confirmation, is painted danger, or deletes', function (): void {
        expect($this->mcpTool('filament_archive_order')->safety->destructive)->toBeTrue()
            ->and($this->mcpTool('filament_archive_order')->authority->confirm)->toBeTrue()
            ->and($this->mcpTool('filament_delete_order')->safety->destructive)->toBeTrue()
            ->and($this->mcpTool('filament_touch_order')->safety->destructive)->toBeFalse();
    });

    it('says it deletes data of an action that does, and of no other destructive one', function (): void {
        configureOrderActions(['edit:delete' => ORDER_AUTHORITY, 'edit:settle' => ORDER_AUTHORITY, 'edit:archive' => ORDER_AUTHORITY]);

        expect($this->mcpTool('filament_delete_order')->description)->toContain('Are you sure you would like to do this? Deletes data.')
            ->and($this->mcpTool('filament_settle_order')->description)->toContain('May make a change that is hard to undo.')->not->toContain('Deletes')
            ->and($this->mcpTool('filament_archive_order')->description)->toContain('Are you sure you would like to do this? May make a change that is hard to undo.')
            ->and($this->mcpTool('filament_settle_order')->safety->destructive)->toBeTrue()
            ->and($this->mcpTool('filament_settle_order')->authority->confirm)->toBeTrue();
    });

    it('marks an action destructive when whether it confirms, or its colour, is decided per record', function (): void {
        configureOrderActions(['edit:reopen' => ORDER_AUTHORITY, 'edit:void' => ORDER_AUTHORITY]);

        expect($this->mcpTool('filament_reopen_order')->safety->destructive)->toBeTrue()
            ->and($this->mcpTool('filament_void_order')->safety->destructive)->toBeTrue();
    });

    it('refuses, with the reason, every shape an agent\'s arguments cannot drive', function (string $entry, string $reason): void {
        configureOrderActions([$entry => ORDER_AUTHORITY]);

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.OrderResource::class.':'.$entry][0]->message)->toContain($reason);
    })->with([
        'a URL' => ['edit:visit', 'opens a URL'],
        'a wizard' => ['edit:onboard', 'is a wizard'],
        'a file upload' => ['edit:attach', 'asks for a file in [receipt]'],
        'a file upload inside a repeater' => ['edit:receipts', 'asks for a file in [lines'],
        'a nested modal action' => ['edit:next', 'has no [next] header action'],
        'a field named as the key' => ['edit:clash', 'a field named [id]'],
        'a bulk action' => ['table:purge', 'is a bulk action'],
        'a record action named as a header action' => ['index:touch', 'has no [touch] header action'],
        'a create button that links to the create page' => ['index:create', 'list [create:create]'],
        'a create page asked for another action' => ['create:other', 'offers only its own form'],
        'a relation manager on the table' => ['table:notes:create', 'relation managers sit on the edit and view pages'],
        'a relationship with no manager' => ['edit:lines:create', 'has no relation manager for [lines]'],
        'no page at all' => ['publish', 'is not <page>:<action>'],
    ]);

    it('serves one of two actions that want the same name, and refuses the other as taken', function (): void {
        configureOrderActions(['edit:delete' => ORDER_AUTHORITY, 'table:delete' => ORDER_AUTHORITY]);

        $this->assertToolExists('filament_delete_order');

        $refused = array_values(array_intersect(
            array_keys($this->mcpTools()->refusals),
            ['filament:'.OrderResource::class.':edit:delete', 'filament:'.OrderResource::class.':table:delete'],
        ));

        expect($refused)->toHaveCount(1);
        $this->assertToolRefused($refused[0], 'MCP_BRIDGE_NAME_TAKEN');
    });

    it('serves both once an entry names one, and a resource on a second panel under that panel\'s word', function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('support')->path('support')->resources([OrderResource::class]));
        configureOrderActions(['edit:delete' => ORDER_AUTHORITY, 'table:delete' => [...ORDER_AUTHORITY, 'name' => 'Delete order from list']]);
        config()->set('mcp-bridge.sources.filament.panel', ['desk', 'support']);

        $pages = fn (string $name): array => Arr::only($this->mcpTool($name)->target->toArray(), ['panel', 'page']);

        expect($pages('filament_delete_order'))->toBe(['panel' => 'desk', 'page' => 'edit'])
            ->and($pages('delete_order_from_list'))->toBe(['panel' => 'desk', 'page' => 'table'])
            ->and($pages('filament_delete_support_order'))->toBe(['panel' => 'support', 'page' => 'edit'])
            ->and($pages('support_delete_order_from_list'))->toBe(['panel' => 'support', 'page' => 'table']);
    });

    it('names an action apart on each panel whichever a resource lists first', function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('support')->path('support')->resources([OrderResource::class]));
        configureOrderActions(['table:delete' => [...ORDER_AUTHORITY, 'name' => 'remove_order']]);
        config()->set('mcp-bridge.sources.filament.panel', ['desk', 'support']);
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => [...ORDER_AUTHORITY, 'panel' => ['support', 'desk']]]);

        expect($this->mcpTool('remove_order')->target->toArray()['panel'])->toBe('support')
            ->and($this->mcpTool('desk_remove_order')->target->toArray()['panel'])->toBe('desk');
    });

    it('serves no action of an excluded resource, one its entry lists included', function (): void {
        configureOrderActions(['edit:publish' => ORDER_AUTHORITY]);
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['exclude' => true]]);

        $this->assertToolMissing('filament_publish_order');
    });

    it('serves no other page\'s action in place of the one an entry names, or names and excludes', function (array $entry, array $served): void {
        configureOrderActions(['edit:delete' => $entry]);
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);

        expect(array_values(array_intersect($this->mcpTools()->names(), ['filament_delete_order', 'remove_order'])))->toBe($served);
    })->with([
        'named' => [['name' => 'remove_order'], ['remove_order']],
        'named and excluded' => [['name' => 'remove_order', 'exclude' => true], []],
    ]);

    it('refuses actions on a panel that scopes to a tenant', function (): void {
        app(PanelRegistry::class)->register(
            Panel::make()->id('tenanted')->path('tenanted')->tenant(PanelUser::class)->resources([OrderResource::class]),
        );
        config()->set('mcp-bridge.sources.filament.panel', 'tenanted');

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.OrderResource::class.':edit:publish'][0]->message)
            ->toContain('scopes records to a tenant');
    });

    it('has the lint report a refused action as an error, since the configuration asked for it', function (): void {
        configureOrderActions(['edit:visit' => ORDER_AUTHORITY]);

        $finding = collect(app(Linter::class)->lint(only: 'filament'))
            ->firstWhere('subject', 'filament:'.OrderResource::class.':edit:visit');

        expect($finding?->code)->toBe('MCP_BRIDGE_SOURCE_REFUSED')
            ->and($finding?->level)->toBe('error');
    });

    it('compiles to the same plain array every time, which survives var_export', function (): void {
        $first = array_map(fn (ToolDefinition $definition): array => $definition->toArray(), app(ManifestCompiler::class)->compile()->definitions);
        $second = array_map(fn (ToolDefinition $definition): array => $definition->toArray(), app(ManifestCompiler::class)->compile()->definitions);

        /** @var list<array<string, mixed>> $exported */
        $exported = eval('return '.var_export($first, true).';');

        expect($second)->toBe($first)
            ->and(array_map(fn (array $definition): array => ToolDefinition::fromArray($definition)->toArray(), $exported))->toBe($first);
    });
});

describe('calling', function (): void {
    beforeEach(function (): void {
        // What `auth:mcp-bridge` does to an MCP request.
        Auth::shouldUse('mcp-bridge');

        $this->owner = orderAgent();
        $this->order = order($this->owner);
    });

    it('is hidden from and refused to a caller without the action\'s own scope or ability, whatever it may read', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['scopes' => ['orders:read'], 'abilities' => ['change-orders']]]);
        $reader = orderAgent(scopes: ['orders:read']);

        $gate = app(AuthorizesTools::class);

        expect($gate->visible($this->mcpTool('filament_get_order'), $reader))->toBeTrue()
            ->and($gate->visible($this->mcpTool('filament_flag_order'), $reader))->toBeFalse()
            ->and($this->callMcpTool('filament_flag_order', ['id' => $this->order->id], $reader)->isError)->toBeTrue()
            ->and($this->order->fresh()?->status)->toBe('draft');

        Gate::define('change-orders', fn (Authenticatable $user): bool => false);

        expect($gate->visible($this->mcpTool('filament_flag_order'), $this->owner))->toBeFalse()
            ->and($this->callMcpTool('filament_flag_order', ['id' => $this->order->id], $this->owner)->isError)->toBeTrue()
            ->and($this->order->fresh()?->status)->toBe('draft');
    });

    it('runs an action with its form: hooks in order, the data, its notification and its redirect', function (): void {
        $result = $this->callMcpTool('filament_publish_order', [
            'id' => $this->order->id,
            'headline' => 'Hello',
            'status' => 'live',
            'tags' => [['name' => 'a'], ['name' => 'b']],
        ], $this->owner);

        expect($result->isError)->toBeFalse()
            ->and(answered($result))->toMatchArray([
                'action' => 'publish',
                'status' => 'success',
                'notifications' => [['title' => 'Published', 'status' => 'success']],
            ])
            ->and(answered($result)['redirect'] ?? '')->toContain("/desk/orders/{$this->order->id}/edit")
            ->and($this->order->fresh()?->headline)->toBe('Hello')
            ->and(EditOrder::$log[0])->toBe('before')
            ->and(EditOrder::$log[2])->toBe('after')
            // A plain list becomes the Repeater's items, and a field left out keeps its default.
            ->and(array_values(EditOrder::$log[1][1]['tags']))->toBe([['name' => 'a'], ['name' => 'b']])
            ->and(EditOrder::$log[1][1]['notify'])->toBeFalse()
            ->and(EditOrder::$log[1][1]['source'])->toBe('panel');
    });

    it('answers Filament\'s own validation per field, without its state path, and runs nothing', function (): void {
        $result = $this->callMcpTool('filament_publish_order', [
            'id' => $this->order->id,
            'headline' => str_repeat('x', 30),
            'contact' => 'nope',
            'status' => 'draft',
        ], $this->owner);

        expect($result->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($result->structured['errors'] ?? []))->toEqualCanonicalizing(['headline', 'contact', 'reason'])
            ->and(EditOrder::$log)->toBe([]);
    });

    it('takes a field shown only for some answers rather than refusing it as unknown', function (): void {
        $result = $this->callMcpTool('filament_publish_order', [
            'id' => $this->order->id,
            'headline' => 'Hello',
            'status' => 'draft',
            'reason' => 'Not ready',
        ], $this->owner);

        expect($result->isError)->toBeFalse();
    });

    it('fires afterStateUpdated for each argument, as typing into the field would', function (): void {
        $this->callMcpTool('filament_slugify_order', ['id' => $this->order->id, 'name' => 'Hello World'], $this->owner);

        expect($this->order->fresh()?->title)->toBe('hello-world');
    });

    it('refuses an action its authorize() denies, through Gate on the default guard', function (): void {
        $clerk = orderAgent(admin: false);
        $own = order($clerk);

        $result = $this->callMcpTool('filament_publish_order', ['id' => $own->id, 'headline' => 'Hi', 'status' => 'live'], $clerk);

        expect($result->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($result->text)->toContain('not available to this user for this record')
            ->and($own->fresh()?->headline)->toBeNull();
    });

    it('answers visible() closures on auth() as the panel would, with the panel guard as the default one', function (): void {
        expect($this->callMcpTool('filament_secret_order', ['id' => $this->order->id], $this->owner)->isError)->toBeFalse()
            ->and($this->order->fresh()?->status)->toBe('secret');

        $clerk = orderAgent(admin: false);

        expect($this->callMcpTool('filament_secret_order', ['id' => order($clerk)->id], $clerk)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN');
    });

    it('refuses a page the resource policy keeps the actor out of', function (): void {
        $result = $this->callMcpTool('filament_secret_order', ['id' => $this->order->id], orderAgent());

        expect($result->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($this->order->fresh()?->status)->toBe('draft');
    });

    it('answers a record the resource query hides exactly as one that does not exist, on a page and in the table', function (string $tool): void {
        $hidden = order($this->owner, ['hidden' => true]);

        $out = $this->callMcpTool($tool, ['id' => $hidden->id], $this->owner);
        $missing = $this->callMcpTool($tool, ['id' => 999], $this->owner);

        expect($out->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($out->text)->toBe($missing->text)
            ->and($hidden->fresh()?->status)->toBe('draft');
    })->with(['filament_flag_order', 'filament_touch_order']);

    it('runs a table record action on the record the table finds, and its policy still applies', function (): void {
        expect($this->callMcpTool('filament_rename_order', ['id' => $this->order->id, 'title' => 'short'], $this->owner)->isError)->toBeFalse()
            ->and($this->order->fresh()?->title)->toBe('short');

        $result = $this->callMcpTool('filament_rename_order', ['id' => $this->order->id, 'title' => 'other'], orderAgent());

        expect($result->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($this->order->fresh()?->title)->toBe('short');
    });

    it('asks for the package\'s confirmation before a destructive action, because Filament\'s never reaches the server', function (): void {
        $preview = $this->callMcpTool('filament_archive_order', ['id' => $this->order->id], $this->owner);

        expect($preview->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED')
            ->and($this->order->fresh()?->status)->toBe('draft');

        expect($this->confirmMcpTool('filament_archive_order', ['id' => $this->order->id], $this->owner)->isError)->toBeFalse()
            ->and($this->order->fresh()?->status)->toBe('archived');

        expect($this->confirmMcpTool('filament_delete_order', ['id' => $this->order->id], $this->owner)->isError)->toBeFalse()
            ->and(Order::query()->find($this->order->id))->toBeNull();
    });

    it('lets an entry turn confirmation off for a destructive action, and on for a harmless one', function (): void {
        configureOrderActions([
            'edit:archive' => [...ORDER_AUTHORITY, 'confirm' => false],
            'edit:publish' => [...ORDER_AUTHORITY, 'confirm' => true],
        ]);

        expect($this->callMcpTool('filament_archive_order', ['id' => $this->order->id], $this->owner)->isError)->toBeFalse()
            ->and($this->order->fresh()?->status)->toBe('archived')
            ->and($this->callMcpTool('filament_publish_order', ['id' => $this->order->id, 'headline' => 'x', 'status' => 'live'], $this->owner)->errorCode)
            ->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED');
    });

    it('leaves the title out of a confirmation when the model hides it', function (Closure $hide): void {
        configureOrderActions(['edit:archive' => ORDER_AUTHORITY]);
        $order = order($this->owner, ['title' => 'Printer']);
        Order::retrieved($hide);

        $asked = $this->callMcpTool('filament_archive_order', ['id' => $order->id], $this->owner);

        expect($asked->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED')
            ->and($asked->structured['confirmation'] ?? [])->not->toHaveKey('subject')
            ->and($asked->text)->not->toContain('Printer');
    })->with([
        'by $hidden' => fn (Order $order) => $order->makeHidden('title'),
        'by $visible' => fn (Order $order) => $order->setVisible(['id', 'status']),
    ]);

    it('names the record and the preview fields in the confirmation, and never a withheld one', function (): void {
        configureOrderActions([
            'edit:archive' => ORDER_AUTHORITY,
            'table:rename' => [...ORDER_AUTHORITY, 'confirm' => true, 'preview' => ['title']],
        ]);
        $order = order($this->owner, ['title' => 'Printer']);

        $archive = $this->callMcpTool('filament_archive_order', ['id' => $order->id], $this->owner);
        $rename = $this->callMcpTool('filament_rename_order', ['id' => $order->id, 'title' => 'Scanner'], $this->owner);

        // The record by its title, and what the form will write.
        expect($archive->structured['confirmation']['subject'] ?? null)->toBe(['title' => 'Printer'])
            ->and($archive->text)->toContain('Printer')
            ->and($rename->structured['confirmation']['subject'] ?? null)->toBe(['title' => 'Scanner']);

        config()->set('mcp-bridge.security.withhold', ['title']);

        expect($this->callMcpTool('filament_archive_order', ['id' => $order->id], $this->owner)->structured['confirmation'] ?? [])
            ->not->toHaveKey('subject');
    });

    it('says what will run in words a person reads, never by the names of classes', function (): void {
        config()->set('mcp-bridge.sources.filament.confirm_changes', true);
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => [...ORDER_AUTHORITY, 'confirm' => true]]);
        config()->set('mcp-bridge.sources.filament.relations', [OrderResource::class => ['view:notes' => [...ORDER_AUTHORITY, 'confirm' => true]]]);
        configureOrderActions(array_fill_keys(['edit:archive', 'table:rename', 'create:create', 'edit:save', 'edit:notes:delete'], ORDER_AUTHORITY));
        $order = order($this->owner);
        $note = OrderNote::query()->create(['order_id' => $order->id, 'body' => 'Call']);

        foreach ([
            'filament_archive_order' => [['id' => $order->id], 'This will run the "Archive" action on one order, as the edit page in the desk panel offers it.'],
            'filament_rename_order' => [['id' => $order->id, 'title' => 'New'], 'This will run the "Rename" action on one order, as the order table in the desk panel offers it.'],
            'filament_create_order' => [['title' => 'New'], 'This will create one order with the form of its create page in the desk panel.'],
            'filament_save_order' => [['id' => $order->id, 'title' => 'New'], 'This will change one order with the form of its edit page in the desk panel.'],
            'filament_delete_order_notes' => [['id' => $order->id, 'note_id' => $note->id], 'This will run the "Delete" action on one order\'s notes, as the notes table on its edit page in the desk panel offers it.'],
            'filament_list_orders' => [[], 'This will list orders as the desk panel shows them in its table, a page at a time.'],
            'filament_list_order_related_notes' => [['id' => $order->id], 'This will list one order\'s notes, as the notes table on its view page in the desk panel shows them, a page at a time.'],
        ] as $tool => [$arguments, $says]) {
            $asked = $this->callMcpTool($tool, $arguments, $this->owner);

            expect($asked->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED', $tool)
                ->and($asked->text)->toContain($says.' Arguments:')
                ->and($asked->text)->not->toContain('OrderResource');
        }
    });

    it('states what the action\'s modal states for the record when asked to, and leaves out Filament\'s own defaults', function (): void {
        configureOrderActions(['edit:book' => ORDER_AUTHORITY, 'edit:archive' => ORDER_AUTHORITY, 'edit:settle' => ORDER_AUTHORITY]);
        $order = order($this->owner, ['title' => 'Printer']);
        $confirmation = fn (string $tool, array $arguments = []): ToolResult => $this->callMcpTool($tool, ['id' => $order->id, ...$arguments], $this->owner);

        // Off unless the application turns it on: the modal's words are the
        // application's own sentences, which withhold and redact cannot reach.
        expect($confirmation('filament_book_order', ['day' => 'mon', 'time' => '09:00'])->structured['confirmation'] ?? [])->not->toHaveKeys(['heading', 'description']);

        config()->set('mcp-bridge.sources.filament.modal_in_confirmation', true);
        $book = $confirmation('filament_book_order', ['day' => 'mon', 'time' => '09:00']);

        expect($book->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED')
            ->and($book->structured['confirmation'] ?? [])->toMatchArray(['heading' => 'Book a slot for Printer', 'description' => 'The slot is held for a day.'])
            ->and($book->text)->toStartWith('The application states: "Book a slot for Printer", "The slot is held for a day.". It acts on {"title":"Printer"}.')
            ->and($confirmation('filament_settle_order')->structured['confirmation']['description'] ?? null)->toBe('Records 875.00 EGP as paid.')
            ->and($confirmation('filament_archive_order')->structured['confirmation'] ?? [])->not->toHaveKeys(['heading', 'description'])
            ->and(EditOrder::$log)->toBe([]);
    });

    it('answers a record the caller cannot reach at the preview, rather than naming it', function (): void {
        $hidden = order($this->owner, ['hidden' => true, 'title' => 'Secret plans']);
        $theirs = order(orderAgent(admin: false), ['title' => 'Not yours']);

        $result = $this->callMcpTool('filament_archive_order', ['id' => $hidden->id], $this->owner);

        expect($result->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($result->text)->not->toContain('Secret')
            ->and($this->callMcpTool('filament_delete_order', ['id' => $theirs->id], orderAgent(admin: false))->text)->not->toContain('Not yours');
    });

    it('refuses a preview field the resource does not show or withholds', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['scopes' => ['orders:read'], 'abilities' => ['change-orders'], 'withhold' => ['title']]]);
        configureOrderActions([
            'edit:archive' => [...ORDER_AUTHORITY, 'preview' => ['headline']],
            'view:flag' => [...ORDER_AUTHORITY, 'preview' => ['title']],
        ]);

        $reasons = fn (string $entry): string => collect($this->mcpTools()->refusals['filament:'.OrderResource::class.':'.$entry] ?? [])->pluck('message')->implode(' ');

        expect($reasons('edit:archive'))->toContain('its preview names [headline]')
            ->and($reasons('view:flag'))->toContain('its preview names [title]');
    });

    it('limits a tool by its entry\'s own rate', function (): void {
        configureOrderActions(['view:flag' => [...ORDER_AUTHORITY, 'rate_limit' => '1/minute']]);

        expect($this->callMcpTool('filament_flag_order', ['id' => $this->order->id], $this->owner)->isError)->toBeFalse()
            ->and($this->callMcpTool('filament_flag_order', ['id' => $this->order->id], $this->owner)->errorCode)->toBe('MCP_BRIDGE_RATE_LIMITED');
    });

    it('tells a halt, a cancel, a reported failure and an exception apart from success', function (string $tool, string $code, string $status, ?string $text): void {
        $result = $this->callMcpTool($tool, ['id' => $this->order->id], $this->owner);

        expect($result->errorCode)->toBe($code)
            ->and($this->order->fresh()?->status)->toBe($status);

        if ($text !== null) {
            expect($result->text)->toContain($text);
        }
    })->with([
        // A halt keeps what was written before it, as Filament does.
        'halt' => ['filament_halts_order', 'MCP_BRIDGE_FILAMENT_STOPPED', 'halted', 'Held for review'],
        'cancel' => ['filament_cancels_order', 'MCP_BRIDGE_FILAMENT_STOPPED', 'draft', 'stopped before it finished'],
        'failure()' => ['filament_fails_order', 'MCP_BRIDGE_FILAMENT_FAILED', 'draft', 'The courier refused it'],
        'an exception' => ['filament_throws_order', 'MCP_BRIDGE_SERVER_ERROR', 'draft', null],
    ]);

    it('never answers success for an action that sent a danger notification, and says to look before trying again', function (string $action, string $tool, array $notifications): void {
        configureOrderActions(["edit:{$action}" => ORDER_AUTHORITY]);
        Event::fake([ToolCalled::class]);

        $result = $this->callMcpTool($tool, ['id' => $this->order->id], $this->owner);

        // Not an error: a client retries one, and part of the work may be saved.
        expect($result->isError)->toBeFalse()
            ->and($result->errorCode)->toBe('MCP_BRIDGE_UNCERTAIN')
            ->and($result->text)->toStartWith('The action ran, but it reported a problem. Some of its work may already be saved. Read the notifications and check the record before you try again, because running it twice could repeat the change.')
            ->and(answered($result))->toMatchArray(['action' => $action, 'status' => 'uncertain', 'notifications' => $notifications])
            ->and(answered($result)['message'] ?? '')->toContain('check the record before you try again');

        Event::assertDispatched(fn (ToolCalled $event): bool => $event->outcome === Outcome::Failed && $event->result->errorCode === 'MCP_BRIDGE_UNCERTAIN');
    })->with([
        'alone' => ['charge', 'filament_charge_order', [['title' => 'The receipt was not sent', 'body' => 'Mail is down', 'status' => 'danger']]],
        'beside its success' => ['dispatch', 'filament_dispatch_order', [['title' => 'No courier today', 'status' => 'danger'], ['title' => 'Dispatched', 'status' => 'success']]],
    ]);

    it('answers success for an action that only warned', function (): void {
        configureOrderActions(['edit:warn' => ORDER_AUTHORITY]);

        $result = $this->callMcpTool('filament_warn_order', ['id' => $this->order->id], $this->owner);

        expect($result->errorCode)->toBeNull()
            ->and(answered($result))->toMatchArray(['status' => 'success', 'notifications' => [['title' => 'Low stock', 'status' => 'warning']]]);
    });

    it('never runs an action again for the idempotency key of one that sent a danger notification', function (): void {
        configureOrderActions(['edit:charge' => ORDER_AUTHORITY]);
        EditOrder::$log = [];

        $this->callMcpTool('filament_charge_order', ['id' => $this->order->id], $this->owner, idempotencyKey: 'charge-1');
        $again = $this->callMcpTool('filament_charge_order', ['id' => $this->order->id], $this->owner, idempotencyKey: 'charge-1');

        expect(EditOrder::$log)->toBe(['charge'])
            ->and($again->meta['replayed'] ?? false)->toBeTrue()
            ->and($again->errorCode)->toBe('MCP_BRIDGE_UNCERTAIN')
            ->and(answered($again)['status'] ?? null)->toBe('uncertain');
    });

    it('never answers success for a page form whose save sent a danger notification', function (): void {
        configureOrderActions(['create:create' => ORDER_AUTHORITY, 'edit:save' => ORDER_AUTHORITY]);

        $created = $this->callMcpTool('filament_create_order', ['title' => 'Unsent', 'status' => 'live'], $this->owner);
        $saved = $this->callMcpTool('filament_save_order', ['id' => $this->order->id, 'title' => 'Unsent'], $this->owner);

        expect($created->errorCode)->toBe('MCP_BRIDGE_UNCERTAIN')
            // Named, so the agent can read what was made before it makes another.
            ->and(answered($created))->toMatchArray(['action' => 'create', 'status' => 'uncertain', 'record' => Order::query()->where('status', 'live')->value('id')])
            ->and($saved->errorCode)->toBe('MCP_BRIDGE_UNCERTAIN')
            ->and(answered($saved))->toMatchArray(['action' => 'save', 'status' => 'uncertain', 'record' => $this->order->id]);
    });

    it('reports an exception the action throws to the application, as one thrown anywhere else is', function (): void {
        Exceptions::fake();

        expect($this->callMcpTool('filament_throws_order', ['id' => $this->order->id], $this->owner)->errorCode)->toBe('MCP_BRIDGE_SERVER_ERROR');

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'boom');
    });

    it('reports an exception the confirmation\'s preview of the action throws', function (): void {
        configureOrderActions(['edit:sulks' => [...ORDER_AUTHORITY, 'confirm' => true]]);
        config()->set('mcp-bridge.sources.filament.modal_in_confirmation', true);
        Exceptions::fake();

        expect($this->callMcpTool('filament_sulks_order', ['id' => $this->order->id], $this->owner)->errorCode)->toBe('MCP_BRIDGE_SERVER_ERROR');

        Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'sulked');
    });

    it('puts both guards, the default guard and the panel back as it found them, whatever the answer', function (string $outcome, ?string $code): void {
        $signedIn = orderAgent();
        Auth::guard('web')->setUser($signedIn);
        $panel = Filament::getCurrentPanel();

        [$tool, $arguments, $actor] = match ($outcome) {
            'success' => ['filament_flag_order', ['id' => $this->order->id], $this->owner],
            'refused' => ['filament_secret_order', ['id' => $this->order->id], orderAgent(admin: false)],
            'invalid' => ['filament_publish_order', ['id' => $this->order->id, 'headline' => ''], $this->owner],
            default => ['filament_throws_order', ['id' => $this->order->id], $this->owner],
        };

        expect($this->callMcpTool($tool, $arguments, $actor)->errorCode)->toBe($code)
            ->and(Auth::getDefaultDriver())->toBe('mcp-bridge')
            ->and(Auth::guard('web')->user())->toBe($signedIn)
            ->and(Auth::guard('mcp-bridge')->hasUser())->toBeFalse()
            ->and(Filament::getCurrentPanel())->toBe($panel);
    })->with([
        'success' => ['success', null],
        'refused' => ['refused', 'MCP_BRIDGE_FORBIDDEN'],
        'invalid' => ['invalid', 'MCP_BRIDGE_VALIDATION'],
        'thrown' => ['thrown', 'MCP_BRIDGE_SERVER_ERROR'],
    ]);

    it('removes only its own ActionCalled listener and puts the notification mailbox back', function (): void {
        $heard = [];
        Event::listen(ActionCalled::class, function (mixed $action) use (&$heard): void {
            $heard[] = $action;
        });
        $listeners = count(Event::getRawListeners()[ActionCalled::class] ?? []);
        $mailbox = app(NotificationMailbox::class);

        $this->callMcpTool('filament_flag_order', ['id' => $this->order->id], $this->owner);

        expect($heard)->toHaveCount(1)
            ->and(Event::getRawListeners()[ActionCalled::class] ?? [])->toHaveCount($listeners)
            ->and(app(NotificationMailbox::class))->toBe($mailbox);
    });

    it('runs through the operations endpoint itself, over HTTP, with no session', function (): void {
        app(ManifestRepository::class)->write(app(ManifestCompiler::class)->compile()->definitions);
        test()->actingAs($this->owner, 'mcp-bridge');

        $response = test()->postJson('/mcp/ops', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'tools/call',
            'params' => [
                'name' => 'filament_flag_order',
                'arguments' => ['id' => $this->order->id],
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientCapabilities' => [],
                    'io.modelcontextprotocol/clientInfo' => ['name' => 'pest', 'version' => '1.0.0'],
                ],
            ],
        ], [
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => 'tools/call',
            'Mcp-Name' => 'filament_flag_order',
        ]);

        $response->assertOk();

        expect($response->json('result.isError'))->toBeFalse()
            ->and(DB::table('orders')->where('id', $this->order->id)->value('status'))->toBe('flagged');
    });
});

describe('reading through the table the panel shows', function (): void {
    beforeEach(function (): void {
        Auth::shouldUse('mcp-bridge');

        $this->admin = orderAgent();
        $this->clerk = orderAgent(admin: false);
        $this->theirs = order($this->admin, ['title' => 'Theirs']);
        $this->mine = order($this->clerk, ['title' => 'Mine']);
        $this->private = order($this->admin, ['title' => 'Private']);
    });

    /** @param class-string $resource */
    function readable(string $resource): void
    {
        config()->set('mcp-bridge.sources.filament.resources', [$resource => ORDER_AUTHORITY]);
        config()->set('mcp-bridge.sources.filament.actions', []);
    }

    /** @return list<mixed> */
    function titles(ToolResult $result): array
    {
        $rows = $result->structured['data'] ?? [];

        return collect(is_array($rows) ? $rows : [])->pluck('title')->sort()->values()->all();
    }

    it('lists what the table\'s modifyQueryUsing() and the page\'s getTableQuery() leave this person, not the whole resource query', function (): void {
        readable(OrderResource::class);

        expect(titles($this->callMcpTool('filament_list_orders', [], $this->clerk)))->toBe(['Mine'])
            ->and(titles($this->callMcpTool('filament_list_orders', [], $this->admin)))->toBe(['Mine', 'Theirs']);
    });

    it('gets a record no table shows this person as missing when the resource shows records nowhere else', function (): void {
        readable(LedgerResource::class);

        $hidden = $this->callMcpTool('filament_get_order', ['id' => $this->theirs->id], $this->clerk);

        expect($hidden->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($hidden->text)->toBe($this->callMcpTool('filament_get_order', ['id' => 999], $this->clerk)->text)
            ->and(answered($this->callMcpTool('filament_get_order', ['id' => $this->mine->id], $this->clerk))['title'] ?? null)->toBe('Mine');
    });

    it('gets a record its own page would show, whatever the table narrows', function (): void {
        readable(OrderResource::class);

        expect(answered($this->callMcpTool('filament_get_order', ['id' => $this->theirs->id], $this->clerk))['title'] ?? null)->toBe('Theirs');
    });
});

describe('expose = all', function (): void {
    beforeEach(function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
        config()->set('mcp-bridge.sources.filament.actions', []);
    });

    it('serves every resource on the panel and every action it offers, behind the scope for its kind and the model policy', function (): void {
        $names = $this->mcpTools()->names();

        expect($names)->toContain(
            'filament_list_orders', 'filament_get_order', 'filament_publish_order', 'filament_flag_order', 'filament_rename_order',
            'filament_save_order', 'filament_create_order', 'filament_archive_drafts_order', 'filament_create_order_notes', 'filament_delete_order_notes',
        )
            // A second resource on the same model is told apart by its own name.
            ->and($names)->toContain('filament_list_ledgers', 'filament_get_ledger', 'filament_create_ledger')
            // A link, a wizard, a bulk action: nothing an agent can run.
            ->and($names)->not->toContain('filament_visit_order', 'filament_onboard_order', 'filament_purge_order', 'filament_edit_order')
            ->and($this->mcpTool('filament_list_orders')->authority->scopes)->toBe(['panel:read'])
            ->and($this->mcpTool('filament_list_orders')->authority->abilities)->toBe(['viewAny,'.Order::class])
            ->and($this->mcpTool('filament_publish_order')->authority->scopes)->toBe(['panel:write'])
            ->and($this->mcpTool('filament_publish_order')->authority->abilities)->toBe(['viewAny,'.Order::class])
            ->and($this->mcpTool('filament_create_order')->authority->abilities)->toBe(['create,'.Order::class])
            // One name, one tool: the edit page's delete, not the table's.
            ->and($this->mcpTool('filament_delete_order')->candidateId)->toBe('filament:'.OrderResource::class.':edit:delete')
            ->and(collect(app(Linter::class)->lint())->where('level', 'error')->all())->toBe([]);
    });

    it('honours what a resource of a later named panel declares, and names its tools for that panel', function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('back')->path('back')->resources([DeclaredOrderResource::class]));
        config()->set('mcp-bridge.sources.filament.panel', ['desk', 'back']);

        $names = $this->mcpTools()->names();

        // The first panel's tools keep their names, its delete among them.
        expect($names)->toContain('filament_list_orders', 'filament_delete_order', 'filament_list_back_orders', 'filament_archive_back_order', 'mark_order')
            // #[McpAction(exclude: true)] on the later panel's resource is read, not passed over.
            ->and($names)->not->toContain('filament_delete_back_order')
            ->and($this->mcpTool('filament_publish_back_order')->target->toArray())->toMatchArray(['resource' => DeclaredOrderResource::class, 'panel' => 'back'])
            ->and($this->mcpTool('filament_publish_back_order')->authority->scopes)->toBe(['orders:write']);
    });

    it('lets an entry switch one off, and an excluded action takes its name with it', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [LedgerResource::class => ['exclude' => true]]);
        config()->set('mcp-bridge.sources.filament.actions', [OrderResource::class => ['edit:delete' => ['exclude' => true], 'edit:publish' => ['exclude' => true, ...ORDER_AUTHORITY]]]);

        expect($this->mcpTools()->names())->not->toContain('filament_list_ledgers', 'filament_create_ledger', 'filament_delete_order', 'filament_publish_order')
            ->and($this->mcpTools()->names())->toContain('filament_list_orders', 'filament_archive_order');
    });

    it('warns of an exclusion that names nothing, since what it was meant for is still served', function (string $setting, string $entry, bool $isWarned): void {
        config()->set("mcp-bridge.sources.filament.{$setting}", [OrderResource::class => [$entry => ['exclude' => true]]]);
        $warned = fn (): array => collect(app(Linter::class)->lint(only: 'filament'))->where('level', 'warning')->filter(fn (Finding $finding): bool => str_ends_with($finding->subject, ":{$entry}"))->pluck('message')->all();

        expect($warned())->toHaveCount($isWarned ? 1 : 0)
            ->and(implode(' ', $warned()))->toContain(...($isWarned ? [$entry, 'nothing is switched off'] : ['']));

        // Nothing is served that nobody listed, so there is nothing to switch off.
        config()->set('mcp-bridge.sources.filament.expose', 'listed');

        expect($warned())->toBe([]);
    })->with([
        'a mistyped action' => ['actions', 'edit:delet', true],
        'a page that is not there' => ['actions', 'edits:delete', true],
        'a mistyped relationship' => ['actions', 'edit:note:create', true],
        'an action' => ['actions', 'edit:delete', false],
        'an action of a relation manager' => ['actions', 'edit:notes:create', false],
        'a mistyped list' => ['relations', 'view:note', true],
        'a list' => ['relations', 'view:notes', false],
    ]);

    it('asks first for every change and no read once confirm_changes says so, and an entry that says no still wins', function (): void {
        config()->set('mcp-bridge.sources.filament.confirm_changes', true);
        config()->set('mcp-bridge.sources.filament.actions', [OrderResource::class => ['table:touch' => ['confirm' => false]]]);

        $asks = collect($this->mcpTools()->definitions)->mapWithKeys(fn (ToolDefinition $tool): array => [$tool->name => $tool->authority->confirm]);

        expect($asks['filament_create_order'])->toBeTrue()
            ->and($asks['filament_save_order'])->toBeTrue()
            ->and($asks['filament_publish_order'])->toBeTrue()
            ->and($asks['filament_archive_order'])->toBeTrue()
            ->and($asks['filament_create_order_notes'])->toBeTrue()
            ->and($asks['filament_touch_order'])->toBeFalse()
            ->and($asks->filter(fn (bool $asks, string $name): bool => $asks && (str_starts_with($name, 'filament_list_') || str_starts_with($name, 'filament_get_')))->all())->toBe([])
            // It asks; it is no more destructive for that.
            ->and($this->mcpTool('filament_publish_order')->safety->destructive)->toBeFalse();
    });

    it('asks as before while confirm_changes is unset, and for one panel when only its entry sets it', function (): void {
        expect($this->mcpTool('filament_publish_order')->authority->confirm)->toBeFalse()
            ->and($this->mcpTool('filament_archive_order')->authority->confirm)->toBeTrue();

        app(PanelRegistry::class)->register(Panel::make()->id('back')->path('back')->resources([DeclaredOrderResource::class]));
        config()->set('mcp-bridge.sources.filament.panel', ['desk', 'back' => ['confirm_changes' => true]]);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_publish_order')->authority->confirm)->toBeFalse()
            ->and($this->mcpTool('filament_publish_back_order')->authority->confirm)->toBeTrue();
    });

    it('runs nothing of a create or an edit until it is confirmed, and names the zone its times are read in', function (): void {
        config()->set('mcp-bridge.sources.filament.confirm_changes', true);
        OrderResource::$timed = true;

        try {
            $agent = orderAgent(scopes: ['panel:write']);
            $order = order($agent);
            $create = ['title' => 'Asked for', 'created_at' => '2027-01-04T09:00:00'];
            $asked = $this->callMcpTool('filament_create_order', $create, $agent);
            $edit = $this->callMcpTool('filament_save_order', ['id' => $order->id, 'title' => 'Renamed'], $agent);

            expect($asked->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED')
                ->and($asked->structured['confirmation']['time_zones'] ?? null)->toBe(['created_at' => 'Africa/Cairo'])
                ->and($edit->structured['confirmation']['time_zones'] ?? null)->toBe(['created_at' => 'Africa/Cairo'])
                ->and(Order::query()->where('title', 'Asked for')->exists())->toBeFalse()
                ->and($order->fresh()?->title)->toBe('Order');

            $this->confirmMcpTool('filament_create_order', $create, $agent);

            // Nine in Cairo, kept in UTC.
            expect(Order::query()->where('title', 'Asked for')->value('created_at')?->toDateTimeString())->toBe('2027-01-04 07:00:00');
        } finally {
            OrderResource::$timed = false;
        }
    });

    it('takes an entry\'s own scopes and abilities over the defaults', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['scopes' => ['orders:read'], 'abilities' => ['view-orders']]]);
        config()->set('mcp-bridge.sources.filament.actions', [OrderResource::class => ['edit:publish' => ORDER_AUTHORITY]]);

        expect($this->mcpTool('filament_list_orders')->authority->scopes)->toBe(['orders:read'])
            ->and($this->mcpTool('filament_list_orders')->authority->abilities)->toBe(['view-orders'])
            ->and($this->mcpTool('filament_publish_order')->authority->abilities)->toBe(['change-orders'])
            ->and($this->mcpTool('filament_archive_order')->authority->abilities)->toBe(['viewAny,'.Order::class]);
    });

    it('refuses a tool whose model policy lacks the method its ability comes from, and says how to fix it', function (): void {
        Gate::policy(Order::class, get_class(new class
        {
            public function viewAny(): bool
            {
                return true;
            }
        }));

        expect($this->mcpTools()->names())->not->toContain('filament_create_order', 'filament_create_ledger')
            ->and($this->mcpTools()->refusals['filament:'.OrderResource::class.':create:create'][0]->message)
            ->toContain('takes its ability from the [create] method')
            ->toContain('write the policy method, or give the entry its own abilities');
    });

    it('refuses every tool of a kind whose scope is unset, and the lint says so once', function (): void {
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read']);

        $errors = collect(app(Linter::class)->lint())->where('level', 'error');

        expect($this->mcpTools()->names())->toContain('filament_list_orders')
            ->and(collect($this->mcpTools()->names())->filter(fn (string $name): bool => ! str_starts_with($name, 'filament_list_') && ! str_starts_with($name, 'filament_get_'))->all())->toBe([])
            ->and($this->mcpTools()->refusals['filament:'.OrderResource::class.':edit:publish'][0]->message)->toContain('sources.filament.scopes.write, which is not set')
            ->and($errors->pluck('code')->all())->toBe(['MCP_BRIDGE_LINT_FILAMENT_SCOPE'])
            ->and($errors->first()?->subject)->toBe('sources.filament.scopes.write');
    });

    it('neither lists nor runs an action for a token holding only the read scope', function (): void {
        $reader = orderAgent(scopes: ['panel:read']);
        $order = order($reader);
        $gate = app(AuthorizesTools::class);

        expect($gate->visible($this->mcpTool('filament_get_order'), $reader))->toBeTrue()
            ->and($gate->visible($this->mcpTool('filament_publish_order'), $reader))->toBeFalse()
            ->and($this->callMcpTool('filament_archive_order', ['id' => $order->id], $reader)->errorCode)->toBe('MCP_BRIDGE_SCOPE');
    });

    it('asks the model policy for a list, so a person it denies is never shown one', function (): void {
        $clerk = orderAgent(admin: false, scopes: ['panel:read']);
        $clerk->forceFill(['panel_access' => false])->save();
        Gate::policy(Order::class, get_class(new class
        {
            public function viewAny(PanelUser $user): bool
            {
                return $user->is_admin;
            }

            public function create(): bool
            {
                return true;
            }
        }));

        expect(app(AuthorizesTools::class)->visible($this->mcpTool('filament_list_orders'), $clerk))->toBeFalse()
            ->and($this->callMcpTool('filament_list_orders', [], $clerk)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN');
    });

    it('keeps a resource\'s tools when one page\'s actions cannot be listed, and the lint names that page', function (): void {
        ViewOrder::$actionsNeedRequest = true;

        try {
            $warnings = collect(app(Linter::class)->lint())->where('level', 'warning')->pluck('subject');

            expect($this->mcpTools()->names())->toContain('filament_list_orders', 'filament_get_order', 'filament_publish_order')
                ->and($this->mcpTools()->names())->not->toContain('filament_flag_order')
                ->and($warnings)->toContain('filament:'.OrderResource::class.':view:*');
        } finally {
            ViewOrder::$actionsNeedRequest = false;
        }
    });

    it('treats any other value as listed, so a typo never serves the whole panel', function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'everything');

        expect($this->mcpTools()->names())->toBe([]);
    });
});

describe('every shape a person can drive', function (): void {
    beforeEach(function (): void {
        Auth::shouldUse('mcp-bridge');

        $this->owner = orderAgent();
        $this->order = order($this->owner, ['title' => 'Printer']);
    });

    it('runs a list page header action, which takes no record', function (): void {
        configureOrderActions(['index:archiveDrafts' => ORDER_AUTHORITY]);
        $live = order($this->owner, ['status' => 'live']);

        expect($this->mcpTool('filament_archive_drafts_order')->input->get('id'))->toBeNull()
            ->and($this->confirmMcpTool('filament_archive_drafts_order', [], $this->owner)->isError)->toBeFalse()
            ->and($this->order->fresh()?->status)->toBe('archived')
            ->and($live->fresh()?->status)->toBe('live');
    });

    it('creates through a modal create button, the record filled from the signed-in user', function (): void {
        config()->set('mcp-bridge.sources.filament.actions', [LedgerResource::class => ['index:create' => ORDER_AUTHORITY]]);

        $result = $this->callMcpTool('filament_create_order', ['title' => 'From the list'], $this->owner);
        $made = Order::query()->where('title', 'From the list')->first();

        expect($result->isError)->toBeFalse()
            ->and(answered($result)['record'] ?? null)->toBe($made?->id)
            ->and($made?->user_id)->toBe($this->owner->id);
    });

    it('creates through the create page\'s form, and refuses what the form refuses', function (): void {
        configureOrderActions(['create:create' => ORDER_AUTHORITY]);

        $result = $this->callMcpTool('filament_create_order', ['title' => 'Made on the page', 'status' => 'live'], $this->owner);
        $made = Order::query()->where('title', 'Made on the page')->first();
        $invalid = $this->callMcpTool('filament_create_order', ['title' => str_repeat('x', 60)], $this->owner);

        expect($result->isError)->toBeFalse()
            ->and(answered($result))->toMatchArray(['action' => 'create', 'status' => 'success', 'record' => $made?->id])
            ->and(answered($result)['redirect'] ?? '')->toContain('/desk/orders/')
            ->and($made?->user_id)->toBe($this->owner->id)
            ->and($made?->status)->toBe('live')
            ->and($invalid->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($invalid->structured['errors'] ?? []))->toBe(['title']);
    });

    it('saves the edit page\'s form with only what changes, and never hands the record to the caller', function (): void {
        configureOrderActions(['edit:save' => ORDER_AUTHORITY]);
        $editor = orderAgent();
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

            public function update(): bool
            {
                return true;
            }
        }));

        $input = $this->mcpTool('filament_save_order')->input;
        $result = $this->callMcpTool('filament_save_order', ['id' => $this->order->id, 'title' => 'Renamed'], $editor);

        expect($input->get('title')?->required)->toBeFalse()
            ->and($result->isError)->toBeFalse()
            ->and($this->order->fresh()?->title)->toBe('Renamed')
            ->and($this->order->fresh()?->status)->toBe('draft')
            ->and($this->order->fresh()?->user_id)->toBe($this->owner->id);
    });

    it('serves a record action of a relation manager whose form asks for the related record', function (): void {
        configureOrderActions(['edit:notes:reword' => ORDER_AUTHORITY]);
        $note = OrderNote::query()->create(['order_id' => $this->order->id, 'body' => 'Call the courier']);
        $reword = fn (array $data): ToolResult => $this->callMcpTool('filament_reword_order_notes', ['id' => $this->order->id, 'note_id' => $note->id, 'data' => $data], $this->owner);

        expect($this->mcpTool('filament_reword_order_notes')->input->get('data')?->description)->toContain('body', 'reason')
            // Named as it is sent.
            ->and($reword(['body' => ''])->structured['errors'] ?? [])->toHaveKey('data.body')
            ->and($reword(['body' => 'Wait'])->isError)->toBeFalse()
            ->and($note->refresh()->body)->toBe('Wait');
    });

    it('runs a relation manager\'s header and record actions, on the owner\'s page, for a person it shows them to', function (): void {
        configureOrderActions(['edit:notes:create' => ORDER_AUTHORITY, 'edit:notes:delete' => ORDER_AUTHORITY]);

        $created = $this->callMcpTool('filament_create_order_notes', ['id' => $this->order->id, 'body' => 'Call the courier'], $this->owner);
        $note = OrderNote::query()->first();
        $other = order($this->owner, ['title' => 'Other']);
        $elsewhere = OrderNote::query()->create(['order_id' => $other->id, 'body' => 'Not this order']);

        expect($created->isError)->toBeFalse()
            ->and($note?->order_id)->toBe($this->order->id)
            ->and($note?->user_id)->toBe($this->owner->id)
            ->and($this->mcpTool('filament_delete_order_notes')->input->get('note_id'))->not->toBeNull()
            // A related record is found through the owner's relation, never another order's.
            ->and($this->confirmMcpTool('filament_delete_order_notes', ['id' => $this->order->id, 'note_id' => $elsewhere->id], $this->owner)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($this->confirmMcpTool('filament_delete_order_notes', ['id' => $this->order->id, 'note_id' => $note?->id], $this->owner)->isError)->toBeFalse()
            ->and(OrderNote::query()->find($note?->id))->toBeNull();

        $clerk = orderAgent(admin: false);
        $theirs = order($clerk);

        expect($this->callMcpTool('filament_create_order_notes', ['id' => $theirs->id, 'body' => 'x'], $clerk)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN');
    });

    it('takes a form built per record as one object, held to the form that record gets', function (): void {
        configureOrderActions(['edit:perRecord' => ORDER_AUTHORITY]);

        $ok = $this->callMcpTool('filament_per_record_order', ['id' => $this->order->id, 'data' => ['draft_only' => 'yes']], $this->owner);
        $other = $this->callMcpTool('filament_per_record_order', ['id' => $this->order->id, 'data' => ['live_only' => 'no']], $this->owner);
        $hidden = $this->callMcpTool('filament_per_record_order', ['id' => $this->order->id, 'data' => ['stamp' => 'agent', 'user_id' => 9]], $this->owner);

        expect($this->mcpTool('filament_per_record_order')->input->get('data')?->description)->toContain('draft_only')
            ->and($ok->isError)->toBeFalse()
            ->and(EditOrder::$log[0][1])->toMatchArray(['draft_only' => 'yes', 'stamp' => 'panel'])
            ->and($other->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($other->structured['errors'] ?? []))->toBe(['data.live_only'])
            ->and(array_keys($hidden->structured['errors'] ?? []))->toEqualCanonicalizing(['data.stamp', 'data.user_id']);
    });

    it('fills the form as the action fills it, then lays the agent\'s answers over it', function (): void {
        configureOrderActions(['edit:retitle' => ORDER_AUTHORITY]);

        $this->callMcpTool('filament_retitle_order', ['id' => $this->order->id, 'title' => 'New'], $this->owner);

        expect(EditOrder::$log[0][1])->toBe(['title' => 'New', 'note' => 'From the record']);
    });

    it('gives a live form its answers in the form\'s order, so a reset an earlier field makes does not wipe a later answer', function (): void {
        configureOrderActions(['edit:locate' => ORDER_AUTHORITY]);

        $this->callMcpTool('filament_locate_order', ['id' => $this->order->id, 'city' => 'Cairo', 'country' => 'eg'], $this->owner);

        expect(EditOrder::$log[0][1])->toBe(['country' => 'eg', 'city' => 'Cairo']);
    });

    it('runs an action whose modal offers further actions, as its own submit', function (): void {
        configureOrderActions(['edit:chain' => ORDER_AUTHORITY]);

        expect($this->callMcpTool('filament_chain_order', ['id' => $this->order->id], $this->owner)->isError)->toBeFalse()
            ->and(EditOrder::$log)->toBe(['chain']);
    });
});

describe('a page that manages related records', function (): void {
    beforeEach(function (): void {
        Auth::shouldUse('mcp-bridge');

        $this->owner = orderAgent();
        $this->order = order($this->owner, ['title' => 'Printer']);
        configureOrderActions(array_fill_keys(['notes:stamp', 'notes:table:create', 'notes:table:pin', 'notes:table:delete'], ORDER_AUTHORITY));
    });

    it('serves its header\'s and its table\'s actions, each on the owner, and a record action on a related record too', function (): void {
        $stamp = $this->mcpTool('filament_stamp_order_notes');
        $create = $this->mcpTool('filament_create_order_notes');
        $pin = $this->mcpTool('filament_pin_order_notes');

        expect($pin->target->toArray())->toBe(['type' => 'filament_action', 'resource' => OrderResource::class, 'panel' => 'desk', 'page' => 'notes', 'action' => 'pin', 'relation' => 'table'])
            ->and($pin->target->describe())->toContain('the [pin] action on '.OrderResource::class."'s table on the [notes] page")
            ->and($stamp->target->toArray())->not->toHaveKey('relation')
            ->and($create->input->get('id'))->not->toBeNull()
            ->and($create->input->get('body'))->not->toBeNull()
            ->and($create->input->get('note_id'))->toBeNull()
            ->and($pin->input->get('id')?->description)->toBe('Which order whose notes to act on.')
            ->and($pin->input->get('note_id'))->not->toBeNull()
            ->and($pin->description)->toContain('as the notes table on its notes page')
            ->and($stamp->description)->toContain('as the header of its notes page');
    });

    it('finds the owner through the resource and a related record through the page\'s table query', function (): void {
        $created = $this->callMcpTool('filament_create_order_notes', ['id' => $this->order->id, 'body' => 'Call the courier'], $this->owner);
        $note = OrderNote::query()->first();
        $elsewhere = OrderNote::query()->create(['order_id' => order($this->owner)->id, 'body' => 'Not this order']);
        $private = OrderNote::query()->create(['order_id' => $this->order->id, 'body' => 'private']);
        $pin = fn (int $id): ToolResult => $this->callMcpTool('filament_pin_order_notes', ['id' => $this->order->id, 'note_id' => $id], $this->owner);

        expect($created->isError)->toBeFalse()
            ->and($note?->order_id)->toBe($this->order->id)
            ->and($note?->user_id)->toBe($this->owner->id)
            ->and($pin($note->id ?? 0)->isError)->toBeFalse()
            ->and($note?->fresh()?->body)->toBe('Pinned: Call the courier')
            ->and($pin($elsewhere->id)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($pin($private->id)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($this->callMcpTool('filament_create_order_notes', ['id' => order($this->owner, ['hidden' => true])->id, 'body' => 'x'], $this->owner)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($this->callMcpTool('filament_stamp_order_notes', ['id' => $this->order->id], $this->owner)->isError)->toBeFalse()
            ->and($this->order->fresh()?->headline)->toBe('Noted')
            ->and($this->confirmMcpTool('filament_delete_order_notes', ['id' => $this->order->id, 'note_id' => $note?->id], $this->owner)->isError)->toBeFalse()
            ->and(OrderNote::query()->find($note?->id))->toBeNull();
    });

    it('refuses a person the page\'s own access check refuses, at the confirmation as well', function (): void {
        configureOrderActions(['notes:stamp' => [...ORDER_AUTHORITY, 'confirm' => true], 'notes:table:create' => ORDER_AUTHORITY]);
        $clerk = orderAgent(admin: false);
        $theirs = order($clerk, ['title' => 'Not for clerks']);

        $stamp = $this->callMcpTool('filament_stamp_order_notes', ['id' => $theirs->id], $clerk);

        expect($this->callMcpTool('filament_create_order_notes', ['id' => $theirs->id, 'body' => 'x'], $clerk)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($stamp->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($stamp->text)->not->toContain('Not for clerks')
            ->and($this->callMcpTool('filament_stamp_order_notes', ['id' => $theirs->id], $this->owner)->structured['confirmation']['subject'] ?? null)->toBe(['title' => 'Not for clerks'])
            ->and(OrderNote::query()->count())->toBe(0);
    });

    it('refuses a header action listed as the table\'s and a table action listed as the header\'s, saying which to list', function (): void {
        configureOrderActions(array_fill_keys(['notes:pin', 'notes:table:stamp', 'notes:replies:create'], ORDER_AUTHORITY));

        $reasons = fn (string $entry): string => collect($this->mcpTools()->refusals['filament:'.OrderResource::class.':'.$entry] ?? [])->pluck('message')->implode(' ');

        expect($reasons('notes:pin'))->toContain('has no [pin] header action')
            ->and($reasons('notes:table:stamp'))->toContain('has no [stamp] action in that page\'s table')
            ->and($reasons('notes:table:stamp'))->toContain('Filament said: Action [stamp] not found on table')
            ->and($reasons('notes:replies:create'))->toContain('takes its table\'s actions as [notes:table:create]');
    });

    it('refuses the buttons the table links to its related resource\'s pages, by the rule Filament links them by', function (): void {
        ManageOrderNotes::$linkedResource = OrderNoteResource::class;
        configureOrderActions(array_fill_keys(['notes:table:create', 'notes:table:edit', 'notes:table:jot', 'notes:table:quick', 'notes:table:copy', 'notes:table:pin', 'table:edit', 'table:view'], ORDER_AUTHORITY));
        $refused = fn (string $entry): string => collect($this->mcpTools()->refusals['filament:'.OrderResource::class.":{$entry}"] ?? [])->pluck('message')->implode(' ');

        try {
            expect($refused('notes:table:create'))->toContain('it opens the [create] page of ['.OrderNoteResource::class.'] rather than a modal')
                ->and($refused('notes:table:edit'))->toContain('it opens the [edit] page of ['.OrderNoteResource::class.'] rather than a modal')
                ->and($refused('table:edit'))->toContain('it opens the edit page rather than a modal; list [edit:save]')
                ->and($refused('table:view'))->toContain('it opens the view page rather than a modal')
                ->and($this->mcpTools()->names())->toContain('filament_pin_order_notes', 'filament_jot_order_notes', 'filament_quick_order_notes', 'filament_copy_order_notes');
        } finally {
            ManageOrderNotes::$linkedResource = null;
        }

        // With no related resource, the same buttons are modals.
        $this->refreshMcpTools();

        expect($this->mcpTools()->names())->toContain('filament_create_order_notes', 'filament_edit_order_notes');
    });

    it('runs the buttons the rule keeps as modals, where Filament never mounts a link', function (): void {
        ManageOrderNotes::$linkedResource = OrderNoteResource::class;
        app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, LedgerResource::class, OrderNoteResource::class]));
        require dirname(__DIR__, 2).'/vendor/filament/filament/routes/web.php';
        app('router')->getRoutes()->refreshNameLookups();
        Gate::policy(OrderNote::class, get_class(new class
        {
            public function viewAny(): bool
            {
                return true;
            }

            public function create(): bool
            {
                return true;
            }
        }));
        configureOrderActions(array_fill_keys(['notes:table:jot', 'notes:table:quick'], ORDER_AUTHORITY));

        try {
            expect($this->callMcpTool('filament_jot_order_notes', ['id' => $this->order->id, 'body' => 'In a modal'], $this->owner)->isError)->toBeFalse()
                ->and($this->callMcpTool('filament_quick_order_notes', ['id' => $this->order->id, 'body' => 'Clicked'], $this->owner)->isError)->toBeFalse()
                ->and(OrderNote::query()->pluck('body')->all())->toBe(['In a modal', 'Clicked']);
        } finally {
            ManageOrderNotes::$linkedResource = null;
        }
    });

    it('refuses a view button, which only shows the record in a modal that submits nothing', function (): void {
        configureOrderActions(['notes:table:view' => ORDER_AUTHORITY]);

        expect(collect($this->mcpTools()->refusals['filament:'.OrderResource::class.':notes:table:view'] ?? [])->pluck('message')->implode(' '))
            ->toContain('it only shows something and changes nothing');
    });

    it('is found by expose = all behind the owner\'s authority, and loses a shared name to the edit page\'s relation manager', function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
        config()->set('mcp-bridge.sources.filament.actions', []);

        expect($this->mcpTool('filament_pin_order_notes')->candidateId)->toBe('filament:'.OrderResource::class.':notes:table:pin')
            ->and($this->mcpTool('filament_stamp_order_notes')->candidateId)->toBe('filament:'.OrderResource::class.':notes:stamp')
            ->and($this->mcpTool('filament_pin_order_notes')->authority->abilities)->toBe(['viewAny,'.Order::class])
            ->and($this->mcpTool('filament_create_order_notes')->candidateId)->toBe('filament:'.OrderResource::class.':edit:notes:create');

        config()->set('mcp-bridge.sources.filament.authority', 'resource');
        config()->set('mcp-bridge.sources.filament.actions', [OrderResource::class => ['notes:stamp' => ['exclude' => true]]]);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_pin_order_notes')->authority->abilities)->toBe([FilamentExecutor::ACCESS.','.OrderResource::class])
            ->and($this->mcpTools()->names())->not->toContain('filament_stamp_order_notes');
    });

    it('finds nothing under expose = all on a relation manager or a related page whose related resource is excluded', function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
        config()->set('mcp-bridge.sources.filament.actions', []);
        ManageOrderNotes::$linkedResource = OrderNoteResource::class;
        NotesRelationManager::$linkedResource = OrderNoteResource::class;
        // Every entry of either page, served or refused.
        $found = fn (): array => collect([
            ...array_keys($this->mcpTools()->refusals),
            ...array_map(fn (ToolDefinition $definition): string => $definition->candidateId, $this->mcpTools()->definitions),
        ])->filter(fn (string $id): bool => str_starts_with($id, 'filament:'.OrderResource::class.':notes:') || str_starts_with($id, 'filament:'.OrderResource::class.':edit:notes:'))->values()->all();

        try {
            expect($found())->toContain('filament:'.OrderResource::class.':notes:table:pin', 'filament:'.OrderResource::class.':edit:notes:delete');

            config()->set('mcp-bridge.sources.filament.resources', [OrderNoteResource::class => ['exclude' => true]]);
            $this->refreshMcpTools();

            expect($found())->toBe([]);

            // Named by neither page: the panel's resource for the notes' model.
            ManageOrderNotes::$linkedResource = null;
            NotesRelationManager::$linkedResource = null;
            app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, LedgerResource::class, OrderNoteResource::class]));
            $this->refreshMcpTools();

            expect($found())->toBe([]);
        } finally {
            ManageOrderNotes::$linkedResource = null;
            NotesRelationManager::$linkedResource = null;
        }
    });
});

describe('secret inputs', function (): void {
    beforeEach(function (): void {
        Auth::shouldUse('mcp-bridge');

        app(PanelRegistry::class)->register(Panel::make()->id('people')->path('people')->resources([AccountResource::class]));
        config()->set('mcp-bridge.sources.filament.actions', [
            OrderResource::class => array_fill_keys(['edit:invite', 'edit:connect', 'edit:unlock'], ORDER_AUTHORITY),
        ]);
    });

    function refusalsOf(string $resource, string $entry): string
    {
        return collect(app(ManifestCompiler::class)->compile()->refusals["filament:{$resource}:{$entry}"] ?? [])->pluck('message')->implode(' ');
    }

    it('refuses an action whose form asks for a password, a field named as a secret, or one nested under another name', function (): void {
        config()->set('mcp-bridge.security.withhold', ['api_key']);

        $this->assertToolMissing('filament_invite_order')->assertToolMissing('filament_connect_order');

        expect(refusalsOf(OrderResource::class, 'edit:invite'))->toContain('its form asks for a secret')->toContain('passphrase: the form marks it as a password')
            ->and(refusalsOf(OrderResource::class, 'edit:connect'))
            ->toContain('client_secret: security.redact names it')
            ->toContain('credentials.api_key: security.withhold names it')
            ->toContain('hooks.signing_token: security.redact names it')
            ->not->toContain('label');
    });

    it('refuses a create and an edit page whose form sets a password', function (): void {
        config()->set('mcp-bridge.sources.filament.actions', [AccountResource::class => ['create:create' => ORDER_AUTHORITY, 'edit:save' => ORDER_AUTHORITY]]);
        config()->set('mcp-bridge.sources.filament.resources', [AccountResource::class => ['panel' => 'people', ...ORDER_AUTHORITY]]);

        expect(refusalsOf(AccountResource::class, 'create:create'))->toContain('password: the form marks it as a password')
            ->and(refusalsOf(AccountResource::class, 'edit:save'))->toContain('password: the form marks it as a password');
    });

    it('serves the action when its entry accepts the field, and the answer reaches the form', function (): void {
        configureOrderActions(['edit:invite' => [...ORDER_AUTHORITY, 'accept_secrets' => ['passphrase']]]);
        $owner = orderAgent();

        $result = $this->callMcpTool('filament_invite_order', ['id' => order($owner)->id, 'email' => 'a@example.com', 'passphrase' => 'open sesame'], $owner);

        expect($result->isError)->toBeFalse()
            ->and(EditOrder::$log[0])->toBe(['invite', ['email' => 'a@example.com', 'passphrase' => 'open sesame']]);
    });

    it('reports a listed one as an error and one expose = all found as a warning', function (): void {
        $listed = collect(app(Linter::class)->lint(only: 'filament'))->firstWhere('subject', 'filament:'.OrderResource::class.':edit:invite');

        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
        config()->set('mcp-bridge.sources.filament.actions', []);

        $found = collect(app(Linter::class)->lint(only: 'filament'))->firstWhere('subject', 'filament:'.OrderResource::class.':edit:invite');

        expect($listed?->level)->toBe('error')
            ->and($found?->level)->toBe('warning')
            ->and($found?->message)->toContain('passphrase');
    });

    it('refuses a secret when called, for a tool a manifest compiled before served', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [AccountResource::class => ['panel' => 'people', ...ORDER_AUTHORITY]]);
        config()->set('mcp-bridge.sources.filament.actions', [AccountResource::class => ['create:create' => [...ORDER_AUTHORITY, 'accept_secrets' => ['password']]]]);
        $stale = collect(app(ManifestCompiler::class)->compile()->definitions)
            ->first(fn (ToolDefinition $definition): bool => $definition->target instanceof FilamentActionTarget && $definition->target->resource === AccountResource::class);
        config()->set('mcp-bridge.sources.filament.actions', [AccountResource::class => ['create:create' => ORDER_AUTHORITY]]);

        $result = app(FilamentExecutor::class)->execute(callTool($stale, ['name' => 'Huda', 'email' => 'huda@example.com', 'password' => 'open sesame'], orderAgent()));

        expect($result->status)->toBe(422)
            ->and(array_keys($result->payload['errors'] ?? []))->toBe(['password'])
            ->and($result->meta['audit_mask'] ?? null)->toBe(['password'])
            ->and(PanelUser::query()->where('email', 'huda@example.com')->exists())->toBeFalse();
    });

    it('refuses a secret in the form a record gets, when the blank form had none', function (): void {
        $owner = orderAgent();
        $live = order($owner, ['status' => 'live']);

        $refused = $this->callMcpTool('filament_unlock_order', ['id' => $live->id, 'data' => ['note' => 'x', 'pin' => '1234']], $owner);

        expect($this->mcpTool('filament_unlock_order')->input->get('data'))->not->toBeNull()
            ->and($refused->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($refused->structured['errors'] ?? []))->toBe(['data.pin'])
            ->and(EditOrder::$log)->toBe([]);

        configureOrderActions(['edit:unlock' => [...ORDER_AUTHORITY, 'accept_secrets' => ['pin']]]);

        expect($this->callMcpTool('filament_unlock_order', ['id' => $live->id, 'data' => ['note' => 'x', 'pin' => '1234']], $owner)->isError)->toBeFalse();
    });

    it('writes no secret an agent sent to the audit trail, accepted or refused', function (string $tool, array $entry, array $sent, bool $refused, array $written): void {
        $this->withoutDefer();
        configureOrderActions(['edit:'.$tool => [...ORDER_AUTHORITY, ...$entry]]);
        $owner = orderAgent();

        $result = $this->callMcpTool("filament_{$tool}_order", ['id' => order($owner, ['status' => 'live'])->id, ...$sent], $owner);

        expect($result->isError)->toBe($refused)
            ->and(Arr::except(McpAuditEntry::query()->sole()->arguments, 'id'))->toBe($written);
    })->with([
        'accepted' => ['invite', ['accept_secrets' => ['passphrase']], ['email' => 'a@example.com', 'passphrase' => 'open sesame'], false, ['email' => 'a@example.com', 'passphrase' => '[redacted]']],
        'kept out of the form' => ['invite', ['withhold_input' => ['passphrase']], ['email' => 'a@example.com', 'passphrase' => 'open sesame'], true, ['email' => 'a@example.com', 'passphrase' => '[redacted]']],
        'accepted in a form built for the record' => ['unlock', ['accept_secrets' => ['pin']], ['data' => ['note' => 'x', 'pin' => '1234']], false, ['data' => ['note' => 'x', 'pin' => '[redacted]']]],
        'kept out of the form of an action that asks first' => ['invite', ['confirm' => true, 'withhold_input' => ['passphrase']], ['email' => 'a@example.com', 'passphrase' => 'open sesame'], true, ['email' => 'a@example.com', 'passphrase' => '[redacted]']],
        'refused in a form built for the record of an action that asks first' => ['unlock', ['confirm' => true], ['data' => ['note' => 'x', 'pin' => '1234']], true, ['data' => ['note' => 'x', 'pin' => '[redacted]']]],
        'refused in a form built for the record' => ['unlock', [], ['data' => ['note' => 'x', 'pin' => '1234']], true, ['data' => ['note' => 'x', 'pin' => '[redacted]']]],
    ]);
});

describe('fields an agent never fills', function (): void {
    beforeEach(function (): void {
        Auth::shouldUse('mcp-bridge');

        $this->owner = orderAgent();
        $this->order = order($this->owner, ['status' => 'live']);
    });

    it('leaves a field out of a create, takes the form\'s default for it, and refuses it by name when sent', function (): void {
        configureOrderActions(['create:create' => [...ORDER_AUTHORITY, 'withhold_input' => ['status']]]);

        $sent = $this->callMcpTool('filament_create_order', ['title' => 'Sent anyway', 'status' => 'live'], $this->owner);
        $made = $this->callMcpTool('filament_create_order', ['title' => 'Made'], $this->owner);

        expect($this->mcpTool('filament_create_order')->input->get('status')?->hidden)->toBeTrue()
            ->and($sent->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and($sent->structured['errors'] ?? [])->toBe(['status' => ['[status] is never taken from an agent here; leave it out.']])
            ->and(Order::query()->where('title', 'Sent anyway')->exists())->toBeFalse()
            ->and($made->isError)->toBeFalse()
            ->and(Order::query()->where('title', 'Made')->value('status'))->toBe('draft');
    });

    it('keeps the saved value of a field an edit never takes, the resource\'s setting reaching every action', function (): void {
        configureOrderActions(['edit:save' => ORDER_AUTHORITY]);
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => [...ORDER_AUTHORITY, 'withhold_input' => ['status']]]);
        Gate::policy(Order::class, get_class(new class
        {
            public function viewAny(): bool
            {
                return true;
            }

            public function update(): bool
            {
                return true;
            }
        }));

        expect($this->callMcpTool('filament_save_order', ['id' => $this->order->id, 'title' => 'Renamed'], $this->owner)->isError)->toBeFalse()
            ->and($this->order->fresh()?->only('title', 'status'))->toBe(['title' => 'Renamed', 'status' => 'live'])
            ->and($this->callMcpTool('filament_save_order', ['id' => $this->order->id, 'status' => 'draft'], $this->owner)->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and($this->order->fresh()?->status)->toBe('live');
    });

    it('keeps a modal\'s saved values, and refuses a list whose items hold such a field, which would move them', function (): void {
        configureOrderActions(['edit:roster' => [...ORDER_AUTHORITY, 'withhold_input' => ['lead', 'shifts.room', 'venue.door']]]);
        $input = $this->mcpTool('filament_roster_order')->input;
        $call = fn (array $arguments): ToolResult => $this->callMcpTool('filament_roster_order', ['id' => $this->order->id, ...$arguments], $this->owner);
        $list = ['shifts' => ['[shifts] holds [shifts.room] in its items, which is never taken from an agent here, and a list sent would drop or move the saved values onto other items; leave [shifts] out.']];

        $sentInItem = $call(['shifts' => [['day' => 'wed', 'room' => 'B']]]);
        $reordered = $call(['shifts' => [['day' => 'tue'], ['day' => 'mon']]]);
        $emptied = $call(['shifts' => []]);
        $sentAtTop = $call(['lead' => 'Someone else']);
        $sentInGroup = $call(['venue' => ['city' => 'Giza', 'door' => '9']]);

        expect($input->get('lead')?->hidden)->toBeTrue()
            ->and($input->get('shifts.*.room')?->hidden)->toBeTrue()
            // The list holding it is not offered either, since it is refused whole.
            ->and($input->get('shifts')?->hidden)->toBeTrue()
            ->and($input->get('shifts.*.day')?->hidden)->toBeTrue()
            ->and($input->get('venue.city')?->hidden)->toBeFalse()
            ->and($input->get('options_for'))->toBeNull()
            ->and($sentInItem->structured['errors'] ?? [])->toBe($list)
            ->and($reordered->structured['errors'] ?? [])->toBe($list)
            ->and($emptied->structured['errors'] ?? [])->toBe($list)
            ->and(array_keys($sentAtTop->structured['errors'] ?? []))->toBe(['lead'])
            ->and(array_keys($sentInGroup->structured['errors'] ?? []))->toBe(['venue.door'])
            ->and(EditOrder::$log)->toBe([])
            // A group keyed by name keeps the withheld value beside what is sent.
            ->and($call(['venue' => ['city' => 'Giza']])->isError)->toBeFalse()
            ->and(EditOrder::$log[0][1]['lead'] ?? null)->toBe('Lead of Order')
            ->and(EditOrder::$log[0][1]['venue'] ?? null)->toBe(['city' => 'Giza', 'door' => '4'])
            ->and(array_values(EditOrder::$log[0][1]['shifts'] ?? []))->toBe([['day' => 'mon', 'room' => 'A'], ['day' => 'tue', 'room' => 'B']]);
    });

    it('reads a field of a repeater\'s items with or without its star', function (): void {
        configureOrderActions(['edit:roster' => [...ORDER_AUTHORITY, 'withhold_input' => ['shifts.*.room']]]);
        $input = $this->mcpTool('filament_roster_order')->input;
        $sent = $this->callMcpTool('filament_roster_order', ['id' => $this->order->id, 'shifts' => [['day' => 'wed']]], $this->owner);

        expect($input->get('shifts.*.room')?->hidden)->toBeTrue()
            ->and($input->get('shifts')?->hidden)->toBeTrue()
            ->and(array_keys($sent->structured['errors'] ?? []))->toBe(['shifts'])
            ->and(EditOrder::$log)->toBe([]);
    });

    it('holds on a form built per record: neither named nor offered under data, and refused there', function (): void {
        configureOrderActions(['edit:reschedule' => [...ORDER_AUTHORITY, 'withhold_input' => ['room', 'extras.kind']]]);
        $input = $this->mcpTool('filament_reschedule_order')->input;
        $sent = $this->callMcpTool('filament_reschedule_order', ['id' => $this->order->id, 'data' => ['day' => 'mon', 'time' => '09:00', 'room' => 'drop', 'extras' => [['kind' => 'tea']]]], $this->owner);

        expect($input->get('options_for')?->enum)->toBe(['data.day', 'data.time'])
            ->and($input->get('data')?->description)->toContain('they are: day, time, moved_to.')
            ->and($sent->structured['errors'] ?? [])->toBe([
                'data.room' => ['[room] is never taken from an agent here; leave it out.'],
                'data.extras' => ['[extras] holds [extras.kind] in its items, which is never taken from an agent here, and a list sent would drop or move the saved values onto other items; leave [extras] out.'],
            ])
            ->and(EditOrder::$log)->toBe([])
            ->and(array_keys($this->callMcpTool('filament_reschedule_order', ['id' => $this->order->id, 'options_for' => 'data.room'], $this->owner)->structured['errors'] ?? []))->toBe(['options_for'])
            ->and(array_keys($this->callMcpTool('filament_reschedule_order', ['id' => $this->order->id, 'options_for' => 'data.extras.*.kind'], $this->owner)->structured['errors'] ?? []))->toBe(['options_for']);
    });

    it('refuses a form with no record that requires the field, listed as an error and found by expose = all as a warning', function (): void {
        configureOrderActions(['create:create' => [...ORDER_AUTHORITY, 'withhold_input' => ['title']]]);
        $listed = collect(app(Linter::class)->lint(only: 'filament'))->firstWhere('subject', 'filament:'.OrderResource::class.':create:create');

        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
        config()->set('mcp-bridge.sources.filament.actions', []);
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['withhold_input' => ['title']]]);
        $found = collect(app(Linter::class)->lint(only: 'filament'))->firstWhere('subject', 'filament:'.OrderResource::class.':create:create');

        expect($listed?->level)->toBe('error')
            ->and($listed?->message)->toContain('its form requires [title], which withhold_input keeps an agent from filling')
            ->and($found?->level)->toBe('warning')
            // An edit has the record to fill it from.
            ->and(app(ManifestCompiler::class)->compile()->names())->toContain('filament_save_order')->not->toContain('filament_create_order');
    });

    it('holds on a related page\'s form when the related resource names the field', function (): void {
        ManageOrderNotes::$linkedResource = OrderNoteResource::class;
        app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, OrderNoteResource::class]));
        configureOrderActions(['notes:table:jot' => ORDER_AUTHORITY, 'notes:table:pin' => ORDER_AUTHORITY]);
        config()->set('mcp-bridge.sources.filament.resources', [OrderNoteResource::class => ['withhold_input' => ['body']]]);

        try {
            // A create with no record has nothing to fill a required body from.
            expect(collect($this->mcpTools()->refusals['filament:'.OrderResource::class.':notes:table:jot'] ?? [])->pluck('message')->implode(' '))
                ->toContain('its form requires [body], which withhold_input keeps an agent from filling');

            config()->set('mcp-bridge.sources.filament.resources', [OrderNoteResource::class => ['withhold_input' => ['user_id']]]);
            $this->refreshMcpTools();

            expect($this->mcpTool('filament_jot_order_notes')->input->get('user_id')?->hidden)->toBeTrue()
                ->and($this->callMcpTool('filament_jot_order_notes', ['id' => $this->order->id, 'body' => 'Hi', 'user_id' => 7], $this->owner)->structured['errors'] ?? [])
                ->toBe(['user_id' => ['[user_id] is never taken from an agent here; leave it out.']]);
        } finally {
            ManageOrderNotes::$linkedResource = null;
        }
    });

    it('holds on a relation manager\'s form when the panel\'s resource for its records names the field', function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, OrderNoteResource::class]));
        configureOrderActions(['edit:notes:create' => ORDER_AUTHORITY]);
        config()->set('mcp-bridge.sources.filament.resources', [OrderNoteResource::class => ['withhold_input' => ['body']]]);

        expect(collect($this->mcpTools()->refusals['filament:'.OrderResource::class.':edit:notes:create'] ?? [])->pluck('message')->implode(' '))
            ->toContain('its form requires [body], which withhold_input keeps an agent from filling');
    });

    it('serves an action whose secret field an agent never fills, rather than refusing it', function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('people')->path('people')->resources([AccountResource::class]));
        config()->set('mcp-bridge.sources.filament.actions', [OrderResource::class => ['edit:invite' => [...ORDER_AUTHORITY, 'withhold_input' => ['passphrase']]]]);

        expect($this->mcpTools()->refusals['filament:'.OrderResource::class.':edit:invite'] ?? [])->toBe([])
            ->and($this->mcpTool('filament_invite_order')->input->get('passphrase')?->hidden)->toBeTrue();
    });
});

describe('choices worked out from earlier answers', function (): void {
    beforeEach(function (): void {
        Auth::shouldUse('mcp-bridge');
        configureOrderActions(['edit:book' => ORDER_AUTHORITY, 'edit:publish' => ORDER_AUTHORITY]);

        $this->owner = orderAgent();
        $this->order = order($this->owner);
    });

    it('offers options_for on a tool whose form works a field\'s choices out, and on no other', function (): void {
        $input = $this->mcpTool('filament_book_order')->input;

        expect($input->get('options_for')?->enum)->toBe(['time'])
            ->and($input->get('time')?->description)->toContain('ask for them with options_for')
            ->and($input->get('day')?->enum)->toBe(['mon', 'tue'])
            ->and($this->mcpTool('filament_publish_order')->input->get('options_for'))->toBeNull();
    });

    it('answers the choices for the answers given, runs nothing, and asks no confirmation', function (): void {
        $result = $this->callMcpTool('filament_book_order', ['id' => $this->order->id, 'day' => 'mon', 'options_for' => 'time'], $this->owner);

        expect($result->isError)->toBeFalse()
            ->and(answered($result))->toBe(['options_for' => 'time', 'options' => [
                ['value' => '09:00', 'label' => 'Nine in the morning'],
                ['value' => '10:00', 'label' => 'Ten in the morning'],
            ]])
            ->and(answered($this->callMcpTool('filament_book_order', ['id' => $this->order->id, 'day' => 'tue', 'options_for' => 'time'], $this->owner))['options'] ?? null)
            ->toBe([['value' => '14:00', 'label' => 'Two in the afternoon']])
            ->and(EditOrder::$log)->toBe([]);
    });

    it('never spends or answers from an idempotency key, so the choices are the ones there are now', function (): void {
        $ask = fn (): ToolResult => $this->callMcpTool('filament_book_order', ['id' => $this->order->id, 'day' => 'mon', 'options_for' => 'time'], $this->owner, idempotencyKey: 'k1');

        expect($ask()->isError)->toBeFalse()
            ->and($ask()->meta)->not->toHaveKey('replayed')
            ->and(EditOrder::$log)->toBe([]);
    });

    it('keeps every other check: a token without the scope is refused', function (): void {
        $reader = orderAgent(scopes: ['orders:read']);

        expect($this->callMcpTool('filament_book_order', ['id' => order($reader)->id, 'day' => 'mon', 'options_for' => 'time'], $reader)->errorCode)->toBe('MCP_BRIDGE_SCOPE');
    });

    it('refuses options_for on a field whose choices are written down, and a value that names no field, running nothing', function (): void {
        $result = $this->callMcpTool('filament_book_order', ['id' => $this->order->id, 'options_for' => 'day'], $this->owner);

        expect($result->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($result->structured['errors'] ?? []))->toBe(['options_for']);

        foreach (['', ['time'], 0] as $malformed) {
            expect($this->callMcpTool('filament_book_order', ['id' => $this->order->id, 'day' => 'mon', 'time' => '09:00', 'options_for' => $malformed], $this->owner)->errorCode)
                ->toBe('MCP_BRIDGE_VALIDATION');
        }

        expect(EditOrder::$log)->toBe([]);
    });

    it('describes a field fully: helper text, a group\'s label, items, and no PHP class names', function (): void {
        configureOrderActions(['edit:classify' => ORDER_AUTHORITY]);
        $input = $this->mcpTool('filament_classify_order')->input;
        $compiled = app(JsonSchemaCompiler::class)->compile($input, new JsonSchemaTypeFactory);

        expect($input->get('kind')?->description)->toBe('Kind. Only an A can be recorded.')
            ->and($input->get('title')?->description)->toBe('Title.')
            ->and($compiled['title']->toArray()['description'])->toBe('Title.')
            ->and($compiled['code']->toArray()['description'])->toStartWith('Code. Also validated: ')->toContain('it must not be taken already')->toContain('further checks run when it is sent')->not->toContain('Unique', 'Closure')
            ->and($input->get('code')?->unexpressible)->toEqualCanonicalizing(['further checks run when it is sent', 'it must not be taken already'])
            ->and($compiled['tags']->toArray()['items'])->toBe(['type' => 'string'])
            ->and($compiled['related']->toArray()['items']['type'])->toBe('string')
            ->and($input->get('related.*')?->description)->toBe('The key of one of the field\'s choices, found with options_for.');
    });

    it('answers a search-only select\'s choices for a search, as many as its limit, and offers search only then', function (): void {
        configureOrderActions(['edit:classify' => ORDER_AUTHORITY, 'edit:publish' => ORDER_AUTHORITY]);
        $input = $this->mcpTool('filament_classify_order')->input;
        $ask = fn (string $field, string $search): array => answered($this->callMcpTool('filament_classify_order', ['id' => $this->order->id, 'options_for' => $field, 'search' => $search], $this->owner));

        expect($input->get('options_for')?->enum)->toBe(['related', 'parent_id'])
            ->and($input->get('search')?->description)->toContain('the text to search for')
            ->and($input->get('parent_id')?->description)->toContain('found by searching')
            // optionsLimit(1) cuts the two matches to the first.
            ->and($ask('related', 'alpha'))->toBe(['options_for' => 'related', 'options' => [['value' => '1', 'label' => 'Alpha']]])
            ->and($ask('parent_id', 'x')['options'] ?? null)->toBe([['value' => '9', 'label' => 'Match x']])
            ->and($this->mcpTool('filament_publish_order')->input->get('search'))->toBeNull()
            ->and(EditOrder::$log)->toBe([]);
    });

    it('answers the choices of a create page\'s form, and saves nothing', function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('people')->path('people')->resources([AccountResource::class]));
        config()->set('mcp-bridge.sources.filament.resources', [AccountResource::class => ['panel' => 'people', ...ORDER_AUTHORITY]]);
        config()->set('mcp-bridge.sources.filament.actions', [AccountResource::class => ['create:create' => [...ORDER_AUTHORITY, 'accept_secrets' => ['password']]]]);

        $result = $this->callMcpTool('filament_create_panel_user', ['kind' => 'staff', 'options_for' => 'level'], $this->owner);

        expect(answered($result))->toBe(['options_for' => 'level', 'options' => [['value' => '1', 'label' => 'Junior'], ['value' => '2', 'label' => 'Senior']]])
            ->and(PanelUser::query()->count())->toBe(1);
    });

    it('answers the choices of a form built per record, named under data, for that record', function (): void {
        configureOrderActions(['edit:reschedule' => ORDER_AUTHORITY]);
        $input = $this->mcpTool('filament_reschedule_order')->input;

        $result = $this->callMcpTool('filament_reschedule_order', ['id' => $this->order->id, 'data' => ['day' => 'mon'], 'options_for' => 'data.time'], $this->owner);

        expect($input->get('options_for')?->enum)->toBe(['data.day', 'data.time', 'data.room', 'data.extras.*.kind'])
            ->and($input->get('data')?->description)->toContain('ask for them with options_for, as data.day')
            ->and(answered($result))->toBe(['options_for' => 'data.time', 'options' => [['value' => '09:00', 'label' => 'Nine, for Order']]])
            ->and(EditOrder::$log)->toBe([]);
    });

    it('names a zone the picker fixes, and one worked out for the person and record only once the call has them', function (): void {
        configureOrderActions(['edit:meet' => ORDER_AUTHORITY, 'edit:reschedule' => ORDER_AUTHORITY]);
        $input = $this->mcpTool('filament_meet_order')->input;
        $applied = 'A clock time in the time zone the panel applies for the person and the record, which the answer names';
        // The panel's zone for the person, set as the request comes in.
        FilamentTimezone::set('America/New_York');

        expect($input->get('starts_at')?->description)->toContain('A clock time in Africa/Cairo, written as 2027-01-04T09:30:00; an offset sent with it is ignored.')
            ->and($input->get('starts_at')?->format)->toBe('date-time')
            ->and($input->get('ends_at')?->description)->toContain($applied)->not->toContain('UTC')->not->toContain('Tokyo')
            ->and($input->get('at')?->description)->toContain($applied.', written as 09:30;')->not->toContain('UTC')
            ->and($input->get('on')?->description)->toContain('Written as 2027-01-04.')->not->toContain('T09')->not->toContain('clock')
            ->and($input->get('on')?->format)->toBe('date')
            ->and($input->get('on')?->origin)->not->toContain('filament:zone')
            ->and($this->mcpTool('filament_reschedule_order')->input->get('data')?->description)->toContain('moved_to: Moved to. A clock time in Africa/Cairo');

        // Run to completion with a time written as described: read in the picker's zone.
        $run = $this->callMcpTool('filament_meet_order', ['id' => $this->order->id, 'starts_at' => '2027-01-04T09:00:00', 'on' => '2027-01-05'], $this->owner);

        expect($run->isError)->toBeFalse()
            ->and(answered($run)['time_zones'] ?? null)->toBe(['starts_at' => 'Africa/Cairo', 'ends_at' => 'Asia/Tokyo', 'at' => 'America/New_York'])
            ->and(EditOrder::$log[0][1]['starts_at'] ?? null)->toBe('2027-01-04 07:00:00')
            ->and(EditOrder::$log[0][1]['on'] ?? null)->toStartWith('2027-01-05')
            // An offset sent with it changes nothing.
            ->and($this->callMcpTool('filament_meet_order', ['id' => $this->order->id, 'starts_at' => '2027-01-04T09:00:00+05:00'], $this->owner)->isError)->toBeFalse()
            ->and(EditOrder::$log[1][1]['starts_at'] ?? null)->toBe('2027-01-04 07:00:00');
    });

    it('says in words that a field compares with another, naming the other by its label and never by its state path', function (): void {
        configureOrderActions(['edit:meet' => ORDER_AUTHORITY]);
        $input = $this->mcpTool('filament_meet_order')->input;

        expect($input->get('until')?->unexpressible)->toBe(['it must be on or after Meeting day'])
            ->and(app(JsonSchemaCompiler::class)->compile($input, new JsonSchemaTypeFactory)['until']->toArray()['description'])
            ->toContain('Also validated: it must be on or after Meeting day.')
            ->not->toContain('mountedActions')
            ->not->toContain('after_or_equal');
    });

    it('never puts a Livewire state path in a description of any tool the panel offers', function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);

        $said = collect($this->mcpTools()->definitions)->flatMap(fn (ToolDefinition $tool): array => [
            $tool->description,
            ...array_map(fn (Field $field): string => implode(' ', [$field->description ?? '', ...$field->unexpressible]), array_values($tool->input->fields)),
        ])->implode(' ');

        expect($said)->toContain('it must be on or after Meeting day')
            ->not->toContain('mountedActions')
            ->not->toContain('tableFilters');
    });

    it('names the zones a time is read in for this person and record in the confirmation, before anything runs', function (): void {
        configureOrderActions(['edit:meet' => [...ORDER_AUTHORITY, 'confirm' => true], 'edit:reschedule' => [...ORDER_AUTHORITY, 'confirm' => true]]);
        FilamentTimezone::set('America/New_York');

        $meet = $this->callMcpTool('filament_meet_order', ['id' => $this->order->id, 'starts_at' => '2027-01-04T09:00:00'], $this->owner);
        $reschedule = $this->callMcpTool('filament_reschedule_order', ['id' => $this->order->id, 'data' => ['day' => 'mon']], $this->owner);

        expect($meet->structured['confirmation']['time_zones'] ?? null)->toBe(['starts_at' => 'Africa/Cairo', 'ends_at' => 'Asia/Tokyo', 'at' => 'America/New_York'])
            ->and($meet->text)->toContain('"ends_at":"Asia/Tokyo"')
            ->and($meet->structured['confirmation'])->not->toHaveKey('description')
            ->and($reschedule->structured['confirmation']['time_zones'] ?? null)->toBe(['data.moved_to' => 'Africa/Cairo'])
            ->and(EditOrder::$log)->toBe([]);
    });

    it('still asks for the confirmation when the form cannot be opened to name a zone', function (): void {
        configureOrderActions(['edit:sulks' => [...ORDER_AUTHORITY, 'confirm' => true]]);

        $result = $this->callMcpTool('filament_sulks_order', ['id' => $this->order->id], $this->owner);

        expect($result->isError)->toBeFalse()
            ->and($result->structured)->toHaveKey('confirmation')
            ->and($result->structured['confirmation'])->not->toHaveKey('time_zones');
    });

    it('answers every choice of a form built per record, a fixed list and the record\'s own alike', function (): void {
        configureOrderActions(['edit:reschedule' => ORDER_AUTHORITY]);
        $ask = fn (string $field): mixed => answered($this->callMcpTool('filament_reschedule_order', ['id' => $this->order->id, 'options_for' => $field], $this->owner))['options'] ?? null;

        expect($ask('data.day'))->toBe([['value' => 'mon', 'label' => 'Monday'], ['value' => 'tue', 'label' => 'Tuesday']])
            ->and($ask('data.room'))->toBe([['value' => 'keep', 'label' => 'Keep Order'], ['value' => 'drop', 'label' => 'Drop']])
            ->and(answered($this->callMcpTool('filament_reschedule_order', ['id' => $this->order->id, 'data' => ['extras' => [['kind' => null]]], 'options_for' => 'data.extras.*.kind'], $this->owner))['items'] ?? null)
            ->toBe([['path' => 'data.extras.0.kind', 'options' => [['value' => 'tea', 'label' => 'Tea'], ['value' => 'coffee', 'label' => 'Coffee']]]])
            ->and(EditOrder::$log)->toBe([]);
    });

    it('answers the choices of a field of a list\'s items for each item sent, by its place in the list', function (): void {
        configureOrderActions(['edit:plan' => ORDER_AUTHORITY]);

        $result = $this->callMcpTool('filament_plan_order', ['id' => $this->order->id, 'slots' => [['day' => 'mon'], ['day' => 'tue']], 'options_for' => 'slots.*.time'], $this->owner);

        expect($this->mcpTool('filament_plan_order')->input->get('options_for')?->enum)->toBe(['slots.*.time'])
            ->and(answered($result))->toBe(['options_for' => 'slots.*.time', 'items' => [
                ['path' => 'slots.0.time', 'options' => [['value' => '09:00', 'label' => 'Nine in the morning'], ['value' => '10:00', 'label' => 'Ten in the morning']]],
                ['path' => 'slots.1.time', 'options' => [['value' => '14:00', 'label' => 'Two in the afternoon']]],
            ]])
            ->and(answered($this->callMcpTool('filament_plan_order', ['id' => $this->order->id, 'options_for' => 'slots.*.time'], $this->owner))['items'] ?? null)->toBe([])
            ->and($this->callMcpTool('filament_plan_order', ['id' => $this->order->id, 'slots' => [['day' => 'tue', 'time' => '14:00']]], $this->owner)->isError)->toBeFalse()
            ->and(EditOrder::$log[0][0] ?? null)->toBe('plan');
    });

    it('names the choices in the error when the answer is not one of them', function (): void {
        $result = $this->confirmMcpTool('filament_book_order', ['id' => $this->order->id, 'day' => 'tue', 'time' => '09:00'], $this->owner);

        expect($result->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(implode(' ', $result->structured['errors']['time'] ?? []))->toContain('For the answers given it offers: 14:00 (Two in the afternoon).')
            ->and(EditOrder::$log)->toBe([]);
    });
});

describe('narrowing a list as its table does', function (): void {
    beforeEach(function (): void {
        Auth::shouldUse('mcp-bridge');
        readable(OrderResource::class);

        $this->admin = orderAgent();
        $this->clerk = orderAgent(admin: false);

        foreach ([['Bravo', 'live', 'Hi'], ['Alpha', 'draft', null], ['Charlie', 'archived', null], ['Delta', 'live', null]] as $i => [$title, $status, $headline]) {
            order($i % 2 === 0 ? $this->admin : $this->clerk, ['title' => $title, 'status' => $status, 'headline' => $headline])
                ->forceFill(['created_at' => now()->subDays(10 - $i)])->save();
        }
    });

    /** @return list<mixed> */
    function ordered(ToolResult $result): array
    {
        $rows = $result->structured['data'] ?? [];

        return array_column(is_array($rows) ? $rows : [], 'title');
    }

    it('offers the table\'s search, sortable columns, tabs and filters, typed from the table', function (): void {
        $input = $this->mcpTool('filament_list_orders')->input;

        expect($input->get('search'))->not->toBeNull()
            ->and($input->get('sort')?->enum)->toBe(['title', 'status', '-title', '-status'])
            ->and($input->get('tab')?->enum)->toBe(['all', 'live', 'archived'])
            ->and($input->get('filter.status')?->enum)->toBe(['draft', 'live', 'archived'])
            ->and($input->get('filter.headline')?->type)->toBe(FieldType::Boolean)
            ->and($input->get('filter.created.from')?->format)->toBe('date')
            ->and($input->get('filter.created.until'))->not->toBeNull()
            // Offered, and asked about the caller when they call.
            ->and($input->get('filter.owner'))->not->toBeNull()
            // Rows of a relationship: a key, found through a read tool.
            ->and($input->get('filter.author'))->not->toBeNull()
            ->and($input->get('filter.author')?->enum)->toBe([]);
    });

    it('filters by a relationship filter\'s key, as the table does', function (): void {
        expect(ordered($this->callMcpTool('filament_list_orders', ['filter' => ['author' => (string) $this->clerk->id], 'sort' => 'title'], $this->admin)))->toBe(['Alpha', 'Delta']);
    });

    it('searches, orders both ways and filters through the table, its defaults left in place', function (): void {
        expect(ordered($this->callMcpTool('filament_list_orders', ['sort' => 'title'], $this->admin)))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta'])
            ->and(ordered($this->callMcpTool('filament_list_orders', ['sort' => '-title'], $this->admin)))->toBe(['Delta', 'Charlie', 'Bravo', 'Alpha'])
            ->and(ordered($this->callMcpTool('filament_list_orders', ['search' => 'arl'], $this->admin)))->toBe(['Charlie'])
            ->and(ordered($this->callMcpTool('filament_list_orders', ['filter' => ['status' => 'live'], 'sort' => 'title'], $this->admin)))->toBe(['Bravo', 'Delta'])
            ->and(ordered($this->callMcpTool('filament_list_orders', ['filter' => ['headline' => true]], $this->admin)))->toBe(['Bravo'])
            ->and(ordered($this->callMcpTool('filament_list_orders', ['filter' => ['created' => ['from' => now()->subDays(8)->toDateString()]], 'sort' => 'title'], $this->admin)))->toBe(['Charlie', 'Delta'])
            ->and(ordered($this->callMcpTool('filament_list_orders', ['tab' => 'live', 'sort' => '-title'], $this->admin)))->toBe(['Delta', 'Bravo'])
            // The table's own scope still holds under every input.
            ->and(ordered($this->callMcpTool('filament_list_orders', ['sort' => 'title'], $this->clerk)))->toBe(['Alpha', 'Delta']);
    });

    it('refuses by name a filter, a tab or a sort the table does not offer this person, rather than ignoring it', function (): void {
        $owner = $this->callMcpTool('filament_list_orders', ['filter' => ['owner' => (string) $this->admin->id]], $this->clerk);
        $tab = $this->callMcpTool('filament_list_orders', ['tab' => 'archived'], $this->clerk);

        expect($owner->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($owner->structured['errors'] ?? []))->toBe(['filter.owner'])
            ->and($tab->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($tab->structured['errors'] ?? []))->toBe(['tab'])
            ->and(ordered($this->callMcpTool('filament_list_orders', ['filter' => ['owner' => (string) $this->admin->id], 'sort' => 'title'], $this->admin)))->toBe(['Bravo', 'Charlie']);
    });

    it('pages a sort with ties without repeating or skipping a row', function (): void {
        $seen = [];

        foreach ([1, 2, 3, 4] as $page) {
            $seen = [...$seen, ...ordered($this->callMcpTool('filament_list_orders', ['sort' => 'status', 'per_page' => 1, 'page' => $page], $this->admin))];
        }

        expect($seen)->toHaveCount(4)->and(array_unique($seen))->toHaveCount(4);
    });

    it('offers no sort on, search across or filter on a withheld field, and refuses one sent anyway', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => [...ORDER_AUTHORITY, 'withhold' => ['title']]]);
        config()->set('mcp-bridge.security.withhold', ['headline']);

        $input = $this->mcpTool('filament_list_orders')->input;
        $sorted = $this->callMcpTool('filament_list_orders', ['sort' => 'title'], $this->admin);

        expect($input->get('sort')?->enum)->toBe(['status', '-status'])
            ->and($input->get('search'))->toBeNull()
            ->and($input->get('filter.headline'))->toBeNull()
            ->and($input->get('filter.status'))->not->toBeNull()
            ->and($sorted->errorCode)->toBe('MCP_BRIDGE_VALIDATION')
            ->and(array_keys($sorted->structured['errors'] ?? []))->toBe(['sort']);
    });

    it('offers no relationship filter on a withheld relation, its title or its foreign key', function (): void {
        foreach (['user_id', 'user', 'user.name'] as $withheld) {
            config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => [...ORDER_AUTHORITY, 'withhold' => [$withheld]]]);
            $this->refreshMcpTools();

            expect($this->mcpTool('filament_list_orders')->input->get('filter.author'))->toBeNull();
        }
    });

    it('says when no tool lists the records a relationship filter takes, and not when one does', function (): void {
        $said = 'No tool lists the records it takes';

        expect($this->mcpTool('filament_list_orders')->input->get('filter.author')?->description)->toContain($said);

        app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, AccountResource::class]));
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ORDER_AUTHORITY, AccountResource::class => ORDER_AUTHORITY]);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_list_orders')->input->get('filter.author')?->description)->not->toContain($said);

        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ORDER_AUTHORITY, AccountResource::class => ['exclude' => true]]);
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_list_orders')->input->get('filter.author')?->description)->toContain($said);
    });

    it('applies the table\'s default filter and sort, and clears a default the way a person can', function (): void {
        order($this->admin, ['title' => 'Echo', 'status' => 'void']);

        expect(ordered($this->callMcpTool('filament_list_orders', [], $this->admin)))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta'])
            ->and(ordered($this->callMcpTool('filament_list_orders', ['filter' => ['not_void' => false]], $this->admin)))->toBe(['Alpha', 'Bravo', 'Charlie', 'Delta', 'Echo']);
    });

    it('keeps the list when its tabs cannot be read without a request, without the tab input', function (): void {
        ListOrders::$tabsNeedRequest = true;

        try {
            $list = $this->mcpTool('filament_list_orders');
        } finally {
            ListOrders::$tabsNeedRequest = false;
        }

        expect($list->input->get('tab'))->toBeNull()
            ->and($list->input->get('sort'))->not->toBeNull();
    });
});

describe('acting on a row the table is filtered to', function (): void {
    beforeEach(function (): void {
        Auth::shouldUse('mcp-bridge');
        $this->owner = orderAgent();
    });

    it('takes the tab and the filters the list takes, on a record action of a table and nowhere else', function (): void {
        configureOrderActions(array_fill_keys(['table:touch', 'edit:publish', 'notes:table:create', 'notes:table:delete'], ORDER_AUTHORITY));
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => [...ORDER_AUTHORITY, 'withhold' => ['headline']]]);
        $narrows = fn (string $tool): array => array_values(array_filter(
            array_keys($this->mcpTool($tool)->input->fields),
            fn (string $path): bool => $path === 'tab' || str_starts_with($path, 'filter'),
        ));

        expect($narrows('filament_touch_order'))->toBe($narrows('filament_list_orders'))
            ->toContain('tab', 'filter.not_void', 'filter.status')
            ->not->toContain('filter.headline')
            ->and(array_keys($this->mcpTool('filament_touch_order')->input->fields))->not->toContain('sort', 'fields', 'search')
            ->and($narrows('filament_publish_order'))->toBe([])
            ->and($narrows('filament_create_order_notes'))->toBe([])
            ->and($this->mcpTool('filament_touch_order')->description)->toContain('filter')
            ->and($this->mcpTool('filament_publish_order')->description)->not->toContain('filter');
    });

    it('reaches a row a default filter hides once the call clears it, and no row the filter or tab leaves out', function (): void {
        $void = order($this->owner, ['status' => 'void']);
        $draft = order($this->owner);
        $touch = fn (Order $order, array $narrow = []): mixed => $this->callMcpTool('filament_touch_order', ['id' => $order->id, ...$narrow], $this->owner)->errorCode;

        expect($touch($void))->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($touch($void, ['filter' => ['not_void' => false, 'status' => 'live']]))->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($touch($draft, ['tab' => 'live']))->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($void->fresh()?->status)->toBe('void')
            ->and($draft->fresh()?->status)->toBe('draft')
            ->and($touch($void, ['filter' => ['not_void' => false]]))->toBeNull()
            ->and($void->fresh()?->status)->toBe('touched');
    });

    it('finds no row the table\'s own query hides, whatever the call filters by, and names a filter or tab this person has not', function (): void {
        $clerk = orderAgent(admin: false);
        $touch = fn (Order $order, array $narrow): ToolResult => $this->callMcpTool('filament_touch_order', ['id' => $order->id, ...$narrow], $clerk);

        // Another person's, one the resource hides and one the page does.
        foreach ([order($this->owner), order($clerk, ['hidden' => true]), order($clerk, ['title' => 'Private'])] as $order) {
            expect($touch($order, ['filter' => ['not_void' => false], 'tab' => 'all'])->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
                ->and($order->fresh()?->status)->toBe('draft');
        }

        $own = order($clerk);

        expect($touch($own, ['filter' => ['owner' => $clerk->id]]))->errorCode->toBe('MCP_BRIDGE_VALIDATION')->text->toContain('[owner]')
            ->and($touch($own, ['tab' => 'archived']))->errorCode->toBe('MCP_BRIDGE_VALIDATION')->text->toContain('[archived]')
            ->and($own->fresh()?->status)->toBe('draft');
    });

    it('restores a deleted row the call filters to, by the key the resource finds one by', function (?string $keyedBy): void {
        VoucherResource::$keyedBy = $keyedBy;
        registerVouchers();
        config()->set('mcp-bridge.sources.filament.actions', [VoucherResource::class => ['table:restore' => [...ORDER_AUTHORITY, 'preview' => ['code']]]]);
        $voucher = Voucher::query()->create(['code' => 'SPRING']);
        $voucher->delete();
        $named = [$keyedBy ?? 'id' => $voucher->getAttribute($keyedBy ?? 'id')];
        $restore = fn (array $arguments): ToolResult => $this->callMcpTool('filament_restore_voucher', $arguments, $this->owner);

        expect($restore($named)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($restore([...$named, 'filter' => ['trashed' => null]])->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($restore([$keyedBy ?? 'id' => 'not-a-uuid', 'filter' => ['trashed' => true]])->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND');

        $asked = $restore([...$named, 'filter' => ['trashed' => true]]);
        expect($asked->structured['confirmation']['subject'] ?? null)->toBe(['code' => 'SPRING'])
            ->and($voucher->fresh()?->trashed())->toBeTrue();

        $this->confirmMcpTool('filament_restore_voucher', [...$named, 'filter' => ['trashed' => true]], $this->owner);
        expect($voucher->fresh()?->trashed())->toBeFalse();
    })->with(['its id' => [null], 'its code' => ['code']]);

    it('narrows the table of related records the same way', function (): void {
        registerVouchers();
        config()->set('mcp-bridge.sources.filament.actions', [VoucherResource::class => ['children:table:stamp' => ORDER_AUTHORITY]]);
        $voucher = Voucher::query()->create(['code' => 'SPRING']);
        $child = Voucher::query()->create(['code' => 'spent', 'parent_id' => $voucher->id]);
        $other = Voucher::query()->create(['code' => 'spent', 'parent_id' => $child->id]);
        $stamp = fn (Voucher $row, array $narrow = []): mixed => $this->callMcpTool('filament_stamp_voucher_children', ['id' => $voucher->id, 'child_id' => $row->id, ...$narrow], $this->owner)->errorCode;

        expect($stamp($child))->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($stamp($other, ['filter' => ['unspent' => false]]))->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($stamp($child, ['filter' => ['unspent' => false]]))->toBeNull()
            ->and($child->fresh()?->code)->toBe('stamped');
    });

    it('leaves the name to a field of the action\'s own form', function (): void {
        registerVouchers();
        config()->set('mcp-bridge.sources.filament.actions', [VoucherResource::class => ['table:recode' => ORDER_AUTHORITY]]);
        $voucher = Voucher::query()->create(['code' => 'SPRING']);

        expect(array_keys($this->mcpTool('filament_recode_voucher')->input->fields))->toBe(['id', 'filter', 'idempotency_key'])
            ->and($this->callMcpTool('filament_recode_voucher', ['id' => $voucher->id, 'filter' => 'SUMMER'], $this->owner)->isError)->toBeFalse()
            ->and($voucher->fresh()?->code)->toBe('SUMMER');
    });

    afterEach(function (): void {
        if (class_exists(Panel::class)) {
            VoucherResource::$keyedBy = null;
        }
    });
});

describe('entering a panel that requires a verified email', function (): void {
    it('keeps out a user who has not verified one, as the panel would, and lets them in once they have', function (): void {
        Auth::shouldUse('mcp-bridge');
        Filament::getPanel('desk')->emailVerification();

        $user = UnverifiedPanelUser::query()->create(['name' => 'New', 'email' => 'new@example.com', 'password' => 'x', 'is_admin' => true, 'panel_access' => true]);
        $user = $user->withMcpToken($user->createMcpToken('agent', ['orders:write'])->accessToken);
        $order = order($user);

        $refused = $this->callMcpTool('filament_flag_order', ['id' => $order->id], $user);

        expect($refused->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($refused->text)->toContain('may not use this panel')
            ->and($order->fresh()?->status)->toBe('draft');

        $user->markEmailAsVerified();

        expect($this->callMcpTool('filament_flag_order', ['id' => $order->id], $user)->isError)->toBeFalse()
            ->and($order->fresh()?->status)->toBe('flagged');
    });
});

/** Stand in a release that renamed one member, as the next one may. */
function breakFilamentContract(): void
{
    app()->bind(FilamentActionRunner::class, fn ($app) => new class($app->make(LivewireManager::class), $app->make(DataStore::class), $app, $app->make('events'), $app->make(Redactor::class), $app->make(FilamentFieldReader::class), $app->make(UploadStore::class)) extends FilamentActionRunner
    {
        protected function contract(): array
        {
            return [...self::CONTRACT, InteractsWithActions::class => ['callMountedActionNow']];
        }
    });
    app()->forgetInstance(SourceRegistry::class);
}

describe('a Filament that lacks what running an action relies on', function (): void {
    it('is refused at build time, and the lint says so as an error naming the member', function (): void {
        breakFilamentContract();

        $refusal = app(ManifestCompiler::class)->compile()->refusals['filament:'.OrderResource::class.':edit:publish'][0];

        expect($refusal->message)->toContain('lacks ['.InteractsWithActions::class.'::callMountedActionNow]')
            ->and($refusal->message)->toContain(FilamentActionRunner::versions());

        $finding = collect(app(Linter::class)->lint(only: 'filament'))
            ->firstWhere('subject', 'filament:'.OrderResource::class.':edit:publish');

        expect($finding?->level)->toBe('error');
    });

    it('fails the doctor, naming the member, the versions and what to update', function (): void {
        expect(app(Checkup::class)->filament()?->ok)->toBeTrue();

        breakFilamentContract();
        $check = app(Checkup::class)->filament();

        expect($check?->ok)->toBeFalse()
            ->and($check?->detail)->toContain(FilamentActionRunner::versions().' lacks ['.InteractsWithActions::class.'::callMountedActionNow]')
            ->toContain('update filament/filament to 5.12.1 or later, and livewire/livewire with it')
            ->toContain('update kayedspace/laravel-mcp-bridge');
    });

    it('is one lint error that says what stops being served, even where only lists and gets are', function (): void {
        config()->set('mcp-bridge.sources.filament.actions', []);
        config()->set('mcp-bridge.sources.filament.relations', []);

        expect(collect(app(Linter::class)->lint())->firstWhere('code', 'MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED'))->toBeNull();

        breakFilamentContract();
        $findings = collect(app(Linter::class)->lint())->where('code', 'MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED');

        expect($findings)->toHaveCount(1)
            ->and($findings->first()?->level)->toBe('error')
            ->and($findings->first()?->subject)->toBe('sources.filament')
            ->and($findings->first()?->message)->toContain('::callMountedActionNow]')->toContain('no search, sort, tab or filter')
            ->and($findings->first()?->hint)->toContain('Update filament/filament to 5.12.1 or later')
            // Said for the source, so never for one the lint was not asked about.
            ->and(collect(app(Linter::class)->lint(only: 'route'))->where('code', 'MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED'))->toBeEmpty();
    });

    it('sends nobody to their configuration for a listed action or related list the installed Filament cannot serve', function (): void {
        config()->set('mcp-bridge.sources.filament.relations', [OrderResource::class => ['edit:notes' => ORDER_AUTHORITY]]);
        breakFilamentContract();

        $refused = collect(app(Linter::class)->lint(only: 'filament'))->where('code', 'MCP_BRIDGE_SOURCE_REFUSED');

        expect($refused->pluck('subject'))->toContain('filament:'.OrderResource::class.':edit:publish', 'filament:'.OrderResource::class.':list:edit:notes')
            ->and($refused->pluck('level')->unique()->values()->all())->toBe(['error'])
            ->and($refused->pluck('hint')->unique()->values()->all())->toHaveCount(1)
            ->and($refused->first()?->hint)->toContain('no setting or declaration serves it')
            ->toContain('Update filament/filament to 5.12.1 or later');
    });

    it('says it once for a whole panel, not for each action and related list expose = all found', function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'orders:read', 'write' => 'orders:write']);
        config()->set('mcp-bridge.sources.filament.actions', []);
        Gate::policy(Order::class, OrderPolicy::class);
        breakFilamentContract();

        expect(collect(app(Linter::class)->lint(only: 'filament'))->where('level', '!=', 'note')->pluck('code')->all())
            ->toBe(['MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED']);
    });

    it('refuses at call time from a manifest compiled before the upgrade, naming the version, and writes nothing', function (): void {
        Auth::shouldUse('mcp-bridge');
        $owner = orderAgent();
        $order = order($owner);
        $this->mcpTool('filament_flag_order');

        breakFilamentContract();
        $result = $this->callMcpTool('filament_flag_order', ['id' => $order->id], $owner);

        expect($result->errorCode)->toBe('MCP_BRIDGE_SERVER_ERROR')
            ->and($result->text)->toContain('callMountedActionNow')
            ->and($result->text)->toContain('filament/filament v')
            ->and($order->fresh()?->status)->toBe('draft');
    });
});

describe('a record key the model refuses', function (): void {
    it('answers a malformed UUID as a record that does not exist, in get, the confirmation and the run', function (): void {
        registerVouchers();
        config()->set('mcp-bridge.sources.filament.resources', [VoucherResource::class => ORDER_AUTHORITY]);
        config()->set('mcp-bridge.sources.filament.actions', [VoucherResource::class => ['table:void' => ORDER_AUTHORITY]]);
        Auth::shouldUse('mcp-bridge');
        $agent = orderAgent();
        $voucher = Voucher::query()->create(['code' => 'SPRING']);

        expect($this->callMcpTool('filament_get_voucher', ['id' => $voucher->id], $agent)->isError)->toBeFalse()
            ->and($this->callMcpTool('filament_get_voucher', ['id' => 'not-a-uuid'], $agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($this->callMcpTool('filament_void_voucher', ['id' => 'not-a-uuid'], $agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND');

        config()->set('mcp-bridge.sources.filament.actions', [VoucherResource::class => ['table:void' => [...ORDER_AUTHORITY, 'confirm' => false]]]);
        $this->refreshMcpTools();

        expect($this->callMcpTool('filament_void_voucher', ['id' => 'not-a-uuid'], $agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($this->callMcpTool('filament_void_voucher', ['id' => $voucher->id], $agent)->isError)->toBeFalse()
            ->and($voucher->fresh()?->code)->toBe('void');
    });

    it('answers a malformed related key as not found, before the database is asked', function (): void {
        registerVouchers();
        config()->set('mcp-bridge.sources.filament.actions', [VoucherResource::class => ['children:table:stamp' => ORDER_AUTHORITY]]);
        Auth::shouldUse('mcp-bridge');
        $agent = orderAgent();
        $voucher = Voucher::query()->create(['code' => 'SPRING']);
        $child = Voucher::query()->create(['code' => 'SPRING-1', 'parent_id' => $voucher->id]);
        $stamp = fn (string $key): ToolResult => $this->callMcpTool('filament_stamp_voucher_children', ['id' => $voucher->id, 'child_id' => $key], $agent);

        expect($stamp('not-a-uuid')->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($stamp($child->id)->isError)->toBeFalse()
            ->and($child->fresh()?->code)->toBe('stamped');
    });
});

describe('declared on the resource', function (): void {
    /** The desk panel with the order resource that declares its actions beside it. */
    function registerDeskPanelWithDeclared(): void
    {
        app(PanelRegistry::class)->register(
            Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, LedgerResource::class, DeclaredOrderResource::class]),
        );
    }

    beforeEach(function (): void {
        registerDeskPanelWithDeclared();
        config()->set('mcp-bridge.sources.filament.actions', []);
        Auth::shouldUse('mcp-bridge');
    });

    it('compiles each #[McpAction] as the same entry under actions would, with a resource\'s #[McpParam] reaching every action', function (): void {
        $names = ['filament_publish_order', 'filament_rename_order', 'filament_archive_order', 'mark_order', 'filament_create_order'];
        $declared = array_map(fn (string $name): array => asServedBy($this->mcpTool($name), OrderResource::class), $names);
        $served = array_values(array_filter($this->mcpTools()->names(), fn (string $name): bool => $name === 'mark_order' || str_starts_with($name, 'filament_')));

        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => ['withhold_input' => ['headline']]]);
        configureOrderActions([
            'edit:publish' => ORDER_AUTHORITY,
            'table:rename' => ORDER_AUTHORITY,
            'edit:archive' => [...ORDER_AUTHORITY, 'confirm' => false, 'rate_limit' => '5/minute'],
            'view:flag' => [...ORDER_AUTHORITY, 'confirm' => true, 'preview' => ['status'], 'name' => 'mark_order'],
            'create:create' => [...ORDER_AUTHORITY, 'withhold_input' => ['status'], 'read_form' => true],
            'edit:delete' => ['exclude' => true],
            'table:delete' => ['exclude' => true],
            'edit:save' => ['confirm' => true],
        ]);
        $this->refreshMcpTools();

        expect($served)->toEqualCanonicalizing($names)
            ->and($this->mcpTool('filament_publish_order')->input->get('headline')?->hidden)->toBeTrue()
            ->and($this->mcpTool('filament_archive_order')->authority->confirm)->toBeFalse()
            ->and($declared)->toBe(array_map(fn (string $name): array => asServedBy($this->mcpTool($name), OrderResource::class), $names));
    });

    it('refuses an action declared without a scope and an ability, as a listed one is', function (): void {
        expect(refusalsOf(DeclaredOrderResource::class, 'edit:save'))->toContain('needs both #[McpScope] and #[McpAbility]');
    });

    it('refuses by name a field the attributes withhold when an agent sends it, the call reading the compiled target', function (): void {
        $owner = orderAgent();
        $order = order($owner, ['status' => 'live']);

        $create = $this->callMcpTool('filament_create_order', ['title' => 'Sent anyway', 'status' => 'live'], $owner);
        $publish = $this->callMcpTool('filament_publish_order', ['id' => $order->id, 'headline' => 'Mine', 'status' => 'live'], $owner);

        expect($this->mcpTool('filament_create_order')->target->toArray()['withhold_input'] ?? null)->toBe(['status', 'headline'])
            ->and($create->structured['errors'] ?? [])->toBe(['status' => ['[status] is never taken from an agent here; leave it out.']])
            ->and(Order::query()->where('title', 'Sent anyway')->exists())->toBeFalse()
            ->and(array_keys($publish->structured['errors'] ?? []))->toBe(['headline'])
            ->and(EditOrder::$log)->toBe([]);
    });

    it('adds an entry to the attributes: abilities add up, its rate limit wins, it never takes a confirmation or an exclusion away', function (): void {
        Gate::define('audit-orders', fn (Authenticatable $user): bool => true);
        config()->set('mcp-bridge.sources.filament.actions', [DeclaredOrderResource::class => [
            'edit:archive' => ['abilities' => ['audit-orders'], 'rate_limit' => '9/minute', 'confirm' => true],
            'view:flag' => ['confirm' => false],
            'edit:delete' => ORDER_AUTHORITY,
            'create:create' => ['read_form' => false],
        ]]);

        $archive = $this->mcpTool('filament_archive_order');

        expect($archive->authority->abilities)->toBe(['change-orders', 'audit-orders'])
            ->and($archive->authority->confirm)->toBeTrue()
            ->and($archive->limits->rateLimit)->toBe('9/minute')
            ->and($this->mcpTool('filament_create_order')->input->get('read_form'))->toBeNull()
            ->and($this->mcpTool('mark_order')->authority->confirm)->toBeTrue()
            ->and($this->mcpTool('mark_order')->origin['name'])->toBe('attribute or entry');

        $this->assertToolMissing('filament_delete_order');
    });

    it('switches an action off under expose = all, and takes each declared authority over the defaults', function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);

        $names = $this->mcpTools()->names();

        expect($names)->toContain('filament_archive_declared_order', 'filament_save_declared_order', 'filament_delete_order')
            ->and($names)->not->toContain('filament_delete_declared_order')
            ->and($this->mcpTool('filament_publish_declared_order')->authority->scopes)->toBe(['orders:write'])
            ->and($this->mcpTool('filament_save_declared_order')->authority->scopes)->toBe(['panel:write'])
            ->and($this->mcpTool('filament_save_declared_order')->authority->confirm)->toBeTrue();
    });
});

describe('declared on the class that has the button', function (): void {
    beforeEach(function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class, BesideOrderResource::class]));
        config()->set('mcp-bridge.sources.filament.actions', []);
        Auth::shouldUse('mcp-bridge');
    });

    it('compiles each as the same entry under actions would', function (): void {
        $names = ['filament_archive_drafts_order', 'filament_rename_order', 'filament_create_order', 'filament_save_order', 'filament_publish_order', 'filament_stamp_order_notes', 'filament_pin_order_notes', 'reword_note'];
        $declared = array_map(fn (string $name): array => asServedBy($this->mcpTool($name), OrderResource::class), $names);

        expect(array_keys($this->mcpTools()->refusals))->toBe(['filament:'.BesideOrderResource::class.':edit:notes:create'])
            ->and($this->mcpTools()->names())->toHaveCount(count($names));

        configureOrderActions([
            ...array_fill_keys(['index:archiveDrafts', 'edit:save', 'edit:publish', 'notes:stamp', 'notes:table:pin'], ORDER_AUTHORITY),
            'table:rename' => [...ORDER_AUTHORITY, 'confirm' => true],
            'create:create' => [...ORDER_AUTHORITY, 'withhold_input' => ['status']],
            'edit:notes:reword' => [...ORDER_AUTHORITY, 'withhold_input' => ['reason'], 'name' => 'reword_note'],
        ]);
        app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class]));
        $this->refreshMcpTools();

        expect($declared)->toBe(array_map(fn (string $name): array => asServedBy($this->mcpTool($name), OrderResource::class), $names));
    });

    it('takes no authority for an action from what its relation manager declares for its list', function (): void {
        expect(refusalsOf(BesideOrderResource::class, 'edit:notes:create'))
            ->toContain('needs both #[McpScope] and #[McpAbility]')
            ->toContain('An action takes its own: `scopes` and `abilities`');
    });

    it('runs no button of another table the page shows this person for the relationship, nor shows what its rows say', function (): void {
        $clerk = orderAgent(admin: false);
        $order = order($clerk);
        $note = OrderNote::query()->create(['order_id' => $order->id, 'body' => 'Call first']);

        $arguments = ['id' => $order->id, 'note_id' => $note->id, 'data' => ['body' => 'Later']];
        $refused = $this->callMcpTool('reword_note', $arguments, $clerk);

        config()->set('mcp-bridge.sources.filament.actions', [BesideOrderResource::class => ['edit:notes:reword' => ['confirm' => true]]]);
        $this->refreshMcpTools();
        $asked = $this->callMcpTool('reword_note', $arguments, $clerk);
        $agreed = $this->confirmMcpTool('reword_note', $arguments, $clerk);

        expect($refused->isError)->toBeTrue()
            ->and($refused->text)->toContain('another table')
            ->and($asked->text)->toContain('Ask the user to confirm')->not->toContain('Call first')
            ->and($agreed->text)->toContain('another table')
            ->and($note->fresh()?->body)->toBe('Call first');
    });

    it('reports once what a page says beside its actions', function (array $entries): void {
        config()->set('mcp-bridge.sources.filament.actions', [BesideOrderResource::class => $entries]);

        $unread = collect(app(Linter::class)->lint(only: 'filament'))->where('code', 'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE');

        expect($unread->pluck('message', 'subject')->all())->toBe([
            'filament:'.BesideOrderResource::class.':edit' => '#[McpRateLimit] is not read on a page of a Filament resource, so it changes nothing here.',
        ])->and($unread)->toHaveCount(1);
    })->with([
        'served' => [[]],
        'each refused' => [array_fill_keys(['edit:save', 'edit:publish', 'edit:notes:reword'], ['rate_limit' => 'never'])],
    ]);

    it('refuses by name a field it withholds when an agent sends it', function (): void {
        $owner = orderAgent();
        $owner->forceFill(['is_admin' => true])->save();
        $order = order($owner);
        $note = OrderNote::query()->create(['order_id' => $order->id, 'body' => 'Call first']);

        $refused = $this->callMcpTool('reword_note', ['id' => $order->id, 'note_id' => $note->id, 'data' => ['body' => 'Later', 'reason' => 'Mine']], $owner);

        expect(array_keys($refused->structured['errors'] ?? []))->toBe(['data.reason'])
            ->and($note->fresh()?->body)->toBe('Call first');
    });

    it('serves a relation manager\'s action on the page an entry names, and adds the entry', function (): void {
        config()->set('mcp-bridge.sources.filament.actions', [BesideOrderResource::class => ['view:notes:reword' => ['abilities' => ['audit-orders']]]]);
        Gate::define('audit-orders', fn (Authenticatable $user): bool => true);

        $ids = collect($this->mcpTools()->definitions)->pluck('candidateId')->merge(array_keys($this->mcpTools()->refusals));

        expect($ids)->toContain('filament:'.BesideOrderResource::class.':view:notes:reword')
            ->and($ids)->not->toContain('filament:'.BesideOrderResource::class.':edit:notes:reword');
    });

    it('lets one resource leave out what a shared class declares', function (array $resource, array $actions): void {
        config()->set('mcp-bridge.sources.filament.resources', $resource);
        config()->set('mcp-bridge.sources.filament.actions', $actions);

        $this->assertToolMissing('reword_note');
    })->with([
        'the action' => [[], [BesideOrderResource::class => ['edit:notes:reword' => ['exclude' => true]]]],
        'the whole resource' => [[BesideOrderResource::class => ['exclude' => true]], []],
        'the whole resource, with an entry for the action' => [[BesideOrderResource::class => ['exclude' => true]], [BesideOrderResource::class => ['edit:notes:reword' => ['confirm' => true]]]],
    ]);

    it('keeps what it declares on each page expose = all finds it on', function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
        app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([BesideOrderResource::class]));
        // Taken off the view page by name, so the edit page's is one that nobody named.
        config()->set('mcp-bridge.sources.filament.actions', [BesideOrderResource::class => ['view:notes:reword' => ['exclude' => true]]]);

        $names = $this->mcpTools()->names();

        expect($names)->toContain('filament_archive_order', 'filament_create_order')
            ->and($names)->not->toContain('filament_reword_order_notes', 'filament_delete_order_notes')
            ->and($this->mcpTool('reword_note')->authority->scopes)->toBe(['orders:write'])
            ->and($this->mcpTool('reword_note')->target->toArray())->toMatchArray(['page' => 'edit', 'withhold_input' => ['reason']])
            ->and($this->mcpTool('filament_rename_order')->authority->scopes)->toBe(['orders:write'])
            ->and($this->mcpTool('filament_archive_order')->authority->scopes)->toBe(['panel:write'])
            ->and($names)->toContain('filament_list_order_related_notes')
            ->and(collect(app(Linter::class)->lint(only: 'filament'))->where('code', 'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE')->pluck('subject')->all())->toBe(['filament:'.BesideOrderResource::class.':edit']);
    });
});
