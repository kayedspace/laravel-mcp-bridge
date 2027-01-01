<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Schemas\Components\Text;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Contracts\AuthorizesTools;
use KayedSpace\McpBridge\Data\Authority;
use KayedSpace\McpBridge\Data\RouteTarget;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Doctor\Checkup;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\AliasedTicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\DeclaredTicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\HidingTicket;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\HidingTicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\IgnoredTicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\KeyedTicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\LoudTicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OpsOnlyUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OptedInTicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ReplyLogResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\WithheldTicketResource;
use KayedSpace\McpBridge\Tests\Fixtures\RulesTenant;
use KayedSpace\McpBridge\Tests\Fixtures\StandInTenant;

/**
 * A panel the resource belongs to, beside the test case's default `admin`
 * one, so the source has to read the panel it was told to rather than
 * whichever is current.
 */
function registerOpsPanel(): void
{
    app(PanelRegistry::class)->register(
        Panel::make()->id('ops')->path('ops')->resources([TicketResource::class]),
    );
}

/** @param array<string, mixed> $settings */
function configureTickets(array $settings = ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']]): void
{
    config()->set('mcp-bridge.sources.filament.enabled', true);
    config()->set('mcp-bridge.sources.filament.panel', 'ops');
    config()->set('mcp-bridge.sources.filament.resources', [TicketResource::class => $settings]);
}

/** @param list<string> $scopes */
function ticketAgent(bool $admin = true, bool $panelAccess = true, array $scopes = ['tickets:read']): PanelUser
{
    $user = PanelUser::query()->create([
        'name' => $admin ? 'Admin' : 'Member',
        'email' => uniqid('agent').'@example.com',
        'password' => 'x',
        'is_admin' => $admin,
        'panel_access' => $panelAccess,
    ]);

    return $user->withMcpToken($user->createMcpToken('agent', $scopes)->accessToken);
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
    Schema::create('tickets', function (Blueprint $table): void {
        $table->id();
        $table->string('title');
        $table->string('status')->default('open');
        $table->string('notes')->nullable();
        $table->string('secret')->nullable();
        $table->string('internal_code')->nullable();
        $table->boolean('archived')->default(false);
        $table->foreignId('author_id')->nullable();
        $table->timestamps();
    });
    Schema::create('ticket_replies', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('ticket_id');
        $table->string('body');
        $table->timestamps();
    });

    createTokensTable();
    createAuditTable();

    config()->set('auth.providers.users.model', PanelUser::class);
    Gate::define('view-tickets', fn (Authenticatable $user): bool => true);

    registerOpsPanel();
    configureTickets();
});

describe('discovery', function (): void {
    it('compiles a list and a get per configured resource, read-only, on the operations server', function (): void {
        $list = $this->mcpTool('filament_list_tickets');
        $get = $this->mcpTool('filament_get_ticket');

        expect($list->server)->toBe('ops')
            ->and($list->safety->readOnly)->toBeTrue()
            ->and($get->safety->readOnly)->toBeTrue()
            ->and($list->authority->scopes)->toBe(['tickets:read'])
            ->and($list->authority->abilities)->toBe(['view-tickets'])
            ->and($list->target->toArray())->toBe([
                'type' => 'filament',
                'resource' => TicketResource::class,
                'panel' => 'ops',
                'operation' => 'list',
            ]);
    });

    it('names the panel without brackets, or by the words panel_names gives it', function (): void {
        expect($this->mcpTool('filament_list_tickets')->description)->toContain('as the ops panel shows them in its table')
            ->and($this->mcpTool('filament_get_ticket')->description)->toContain('with what the ops panel shows on its page.');

        config()->set('mcp-bridge.sources.filament.panel_names', ['ops' => 'the back office']);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_list_tickets')->description)->toContain('as the back office shows them in its table')
            ->and($this->mcpTool('filament_get_ticket')->description)->toContain('with what the back office shows on its page.');
    });

    it('reads the list from the table, leaving out what is hidden from everyone or is not the attribute it names', function (): void {
        $candidate = collect(app(ManifestCompiler::class)->compile()->definitions)
            ->firstWhere('name', 'filament_list_tickets');

        expect($candidate?->output?->fields)->toBe(['id', 'title', 'status', 'author.name', 'internal_code', 'created_at', 'internal_note'])
            ->and(array_keys($candidate?->input->fields ?? []))->toEqualCanonicalizing(['page', 'per_page', 'fields', 'fields.*', 'search']);
    });

    it('reads one record from the infolist, through its layout and into repeated entries', function (): void {
        expect($this->mcpTool('filament_get_ticket')->output?->fields)
            ->toBe(['id', 'title', 'notes', 'author.name', 'author', 'internal_code', 'author.email', 'replies.body'])
            ->and(array_keys($this->mcpTool('filament_get_ticket')->input->fields))->toBe(['id']);
    });

    it('is refused without both a scope and an ability, as every source but routes is', function (): void {
        configureTickets(['scopes' => ['tickets:read']]);

        $this->assertToolMissing('filament_list_tickets')
            ->assertToolRefused('filament:'.TicketResource::class.':list', 'MCP_BRIDGE_SOURCE_REFUSED');

        configureTickets([]);
        $this->refreshMcpTools();

        $this->assertToolMissing('filament_get_ticket');
    });

    it('refuses a resource its panel does not serve, and a panel that scopes to a tenant', function (): void {
        config()->set('mcp-bridge.sources.filament.panel', 'admin');

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.TicketResource::class.':list'][0]->message)
            ->toContain('is not registered on the [admin] panel');

        app(PanelRegistry::class)->register(
            Panel::make()->id('tenanted')->path('tenanted')->tenant(PanelUser::class)->resources([TicketResource::class]),
        );
        config()->set('mcp-bridge.sources.filament.panel', 'tenanted');

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.TicketResource::class.':get'][0]->message)
            ->toContain('scopes records to a tenant');
    });

    it('refuses a class that is not a resource, and a panel nobody registered', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [
            PanelUser::class => ['scopes' => ['x'], 'abilities' => ['y']],
            TicketResource::class => ['scopes' => ['x'], 'abilities' => ['y'], 'panel' => 'missing'],
        ]);

        $refusals = app(ManifestCompiler::class)->compile()->refusals;

        expect($refusals['filament:'.PanelUser::class.':list'][0]->message)->toContain('is not a Filament resource class')
            ->and($refusals['filament:'.TicketResource::class.':list'][0]->message)->toContain('names the panel [missing], which is not registered');
    });

    it('has the lint name every field it left out, and why', function (): void {
        $notes = collect(app(Linter::class)->lint(only: 'filament'))
            ->where('code', 'MCP_BRIDGE_LINT_FIELDS_OMITTED')
            ->keyBy('subject');

        expect($notes['filament:'.TicketResource::class.':list']->message)
            ->toContain('because it is hidden: notes.')
            ->not->toContain('internal_code')
            ->toContain('because its value is computed by a closure: summary.')
            ->toContain('because its value is an aggregate')
            ->toContain('because it shows an image, which never reaches an agent: photo.')
            ->and($notes['filament:'.TicketResource::class.':get']->message)
            ->toContain('because it shows an image, which never reaches an agent: photo.')
            ->toContain('because its value is computed by a closure: reply_summary.')
            ->toContain('because it sits in a layout component with a state path of its own: channel.');
    });

    it('has the lint name a filter whose form has no field, which would otherwise go unsaid', function (): void {
        $filters = [
            Filter::make('mine')->schema([]),
            Filter::make('explained')->schema([Text::make('Only the open ones')]),
            Filter::make('urgent')->toggle(),
        ];

        Table::configureUsing(fn (Table $table): Table => $table->pushFilters($filters), during: function (): void {
            $note = collect(app(Linter::class)->lint(only: 'filament'))
                ->where('code', 'MCP_BRIDGE_LINT_FIELDS_OMITTED')
                ->firstWhere('subject', 'filament:'.TicketResource::class.':list');

            expect($note?->message)->toContain('because their form has no field an agent can fill: filter.mine, filter.explained.')
                ->and($this->mcpTool('filament_list_tickets')->input->fields)->toHaveKey('filter.urgent')
                ->not->toHaveKey('filter.mine')
                ->not->toHaveKey('filter.explained');
        });
    });

    it('prints the lint as one block per finding, with no table to break, errors first', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [TicketResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']], 'App\\Missing' => []]);

        $exit = Artisan::call('mcp-bridge:lint', ['--source' => 'filament']);
        $output = Artisan::output();
        // Lines wrap at whatever width the terminal reports, so the words are
        // matched with their whitespace folded.
        $said = (string) preg_replace('/\\s+/', ' ', $output);

        expect($exit)->toBe(1)
            ->and($output)->not->toContain('+---')->not->toContain('| Level')
            ->and($output)->toContain("\n    Fix: ")
            ->and($said)->toContain('because its value is computed by a closure: summary.')
            ->and(strpos($said, 'ERROR'))->toBeLessThan(strpos($said, 'NOTE'));
    });

    it('tells the doctor which panel it reads through, and when that panel is missing', function (): void {
        expect(app(Checkup::class)->filament()?->ok)->toBeTrue();

        config()->set('mcp-bridge.sources.filament.panel', 'missing');

        expect(app(Checkup::class)->filament()?->detail)->toContain('register the [missing] panel');

        config()->set('mcp-bridge.sources.filament.enabled', false);

        expect(app(Checkup::class)->filament())->toBeNull();
    });

    it('refuses a resource whose table needs a tenant, compiles the rest, and lints it as an error when listed', function (): void {
        app(PanelRegistry::class)->register(
            Panel::make()->id('ops')->path('ops')->resources([TicketResource::class, ReplyLogResource::class]),
        );
        config()->set('mcp-bridge.sources.filament.resources', [
            TicketResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']],
            ReplyLogResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']],
        ]);

        $compiled = app(ManifestCompiler::class)->compile();

        expect(collect($compiled->definitions)->pluck('name'))->toContain('filament_list_tickets')
            ->not->toContain('filament_list_ticket_replies')
            ->and($compiled->refusals['filament:'.ReplyLogResource::class.':list'][0]->message)
            ->toContain('cannot be read without a request: No tenant is initialised.')
            ->and(collect(app(Linter::class)->lint(only: 'filament'))->firstWhere('subject', 'filament:'.ReplyLogResource::class.':list')?->level)
            ->toBe('error');
    });

    it('reads a resource inside schema.context, where the application starts what its table needs', function (): void {
        app(PanelRegistry::class)->register(
            Panel::make()->id('ops')->path('ops')->resources([TicketResource::class, ReplyLogResource::class]),
        );
        config()->set('mcp-bridge.sources.filament.resources', [
            ReplyLogResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']],
        ]);
        config()->set('mcp-bridge.schema.context', StandInTenant::class);

        expect($this->mcpTool('filament_list_ticket_replies')->output?->fields)->toBe(['id', 'body'])
            ->and(RulesTenant::$current)->toBeNull();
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
        // What `auth:mcp-bridge` does to an MCP request: the token guard is
        // the default, and the panel's guard holds nobody.
        Auth::shouldUse('mcp-bridge');

        $this->author = ticketAgent();

        DB::table('tickets')->insert([
            ['id' => 1, 'title' => 'Printer jam', 'status' => 'open', 'notes' => 'Tray 2', 'secret' => 'hunter2', 'internal_code' => 'X1', 'archived' => false, 'author_id' => $this->author->id],
            ['id' => 2, 'title' => 'Old outage', 'status' => 'closed', 'notes' => null, 'secret' => null, 'internal_code' => null, 'archived' => true, 'author_id' => null],
            ['id' => 3, 'title' => 'Restricted', 'status' => 'open', 'notes' => null, 'secret' => null, 'internal_code' => null, 'archived' => false, 'author_id' => null],
        ]);
        DB::table('ticket_replies')->insert([
            ['ticket_id' => 1, 'body' => 'Cleared it.'],
            ['ticket_id' => 1, 'body' => 'Jammed again.'],
        ]);
    });

    it('lists what the resource query shows, with the table fields and never a hidden attribute', function (): void {
        $result = $this->callMcpTool('filament_list_tickets', [], ticketAgent());

        expect($result->isError)->toBeFalse()
            ->and(array_column(listed($result), 'title'))->toBe(['Printer jam', 'Restricted'])
            ->and(listed($result)[0])->toMatchArray(['id' => 1, 'status' => 'open', 'author.name' => 'Admin'])
            ->and(listed($result)[0])->not->toHaveKeys(['notes', 'summary']);
    });

    it('never reads a field the resource withholds, and leaves out one withheld or redacted everywhere', function (): void {
        configureTickets(['scopes' => ['tickets:read'], 'abilities' => ['view-tickets'], 'withhold' => ['status', 'id']]);
        config()->set('mcp-bridge.security.withhold', ['name']);
        config()->set('mcp-bridge.security.redact', ['title']);

        $list = listed($this->callMcpTool('filament_list_tickets', [], ticketAgent()))[0];
        $get = $this->callMcpTool('filament_get_ticket', ['id' => 1], ticketAgent())->structured['data'] ?? [];

        // The key stays: a list row without it could not be read again.
        // Nor is a field named that nobody is sent.
        expect($this->mcpTool('filament_list_tickets')->output?->fields)->toContain('id')->not->toContain('status')->not->toContain('author.name')->not->toContain('title')
            ->and($this->mcpTool('filament_get_ticket')->output?->fields)->toContain('id', 'notes')->not->toContain('author.name')->not->toContain('title')
            ->and($list)->toHaveKey('id')->not->toHaveKeys(['status', 'author.name', 'title'])
            ->and($get)->toHaveKey('notes')->not->toHaveKeys(['author.name', 'title']);
    });

    it('pages within the cap the schema offered', function (): void {
        $result = $this->callMcpTool('filament_list_tickets', ['per_page' => 1, 'page' => 2], ticketAgent());

        expect(array_column(listed($result), 'title'))->toBe(['Restricted'])
            ->and($result->structured['pagination'] ?? null)->toMatchArray(['current_page' => 2, 'per_page' => 1, 'total' => 2]);
    });

    it('reads one record with the infolist fields, related rows included', function (): void {
        $result = $this->callMcpTool('filament_get_ticket', ['id' => 1], ticketAgent());

        expect($result->isError)->toBeFalse()
            ->and($result->structured['data'] ?? null)->toMatchArray([
                'id' => 1,
                'title' => 'Printer jam',
                'notes' => 'Tray 2',
                'author.name' => 'Admin',
                'replies.body' => ['Cleared it.', 'Jammed again.'],
            ])
            // A field naming the relation itself would be the whole related record.
            ->and($result->structured['data'] ?? [])->not->toHaveKey('author');
    });

    it('answers a record the resource query hides exactly as one that does not exist', function (): void {
        $hidden = $this->callMcpTool('filament_get_ticket', ['id' => 2], ticketAgent());
        $missing = $this->callMcpTool('filament_get_ticket', ['id' => 99], ticketAgent());

        expect($hidden->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
            ->and($hidden->text)->toBe($missing->text)
            ->and($hidden->structured)->toBe($missing->structured);
    });

    it('asks the resource policy, through the panel guard, before answering', function (): void {
        $member = ticketAgent(admin: false);

        expect($this->callMcpTool('filament_list_tickets', [], $member)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($this->callMcpTool('filament_get_ticket', ['id' => 1], $member)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($this->callMcpTool('filament_get_ticket', ['id' => 3], ticketAgent())->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN');
    });

    it('keeps out a user the panel would not let in', function (): void {
        $result = $this->callMcpTool('filament_list_tickets', [], ticketAgent(panelAccess: false));

        expect($result->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($result->text)->toContain('may not use this panel');

        // The same row, as a model the panel's guard does not sign in. Local,
        // where Filament lets in a user that is not a FilamentUser, so the
        // guard's model is the only thing keeping it out.
        app()->instance('env', 'local');
        $agent = ticketAgent();
        $stranger = AgentUser::query()->findOrFail($agent->id)->withMcpToken($agent->currentMcpToken());

        expect($this->callMcpTool('filament_list_tickets', [], $stranger)->text)->toContain('may not use this panel');
    });

    it('is refused by the gate to a token without the scope, and to a user without the ability', function (): void {
        expect($this->callMcpTool('filament_list_tickets', [], ticketAgent(scopes: ['other:read']))->errorCode)->toBe('MCP_BRIDGE_SCOPE');

        Gate::define('view-tickets', fn (Authenticatable $user): bool => false);

        expect($this->callMcpTool('filament_list_tickets', [], ticketAgent())->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN');
    });

    it('leaves the panel guard and the current panel as it found them, whatever the answer', function (): void {
        $before = Filament::getCurrentPanel();

        $this->callMcpTool('filament_list_tickets', [], ticketAgent());
        $this->callMcpTool('filament_get_ticket', ['id' => 99], ticketAgent());
        $this->callMcpTool('filament_list_tickets', [], ticketAgent(admin: false));

        expect(Auth::guard('web')->hasUser())->toBeFalse()
            ->and(Auth::guard('mcp-bridge')->hasUser())->toBeFalse()
            ->and(Filament::getCurrentPanel())->toBe($before);

        $signedIn = ticketAgent();
        Auth::guard('web')->setUser($signedIn);

        $this->callMcpTool('filament_list_tickets', [], ticketAgent());

        expect(Auth::guard('web')->user())->toBe($signedIn);
    });

    it('takes no sort, search or filter that compares a withheld field under another name', function (array $withhold, array $sorts, bool $search, bool $filter): void {
        app(PanelRegistry::class)->register(Panel::make()->id('aliased')->path('aliased')->resources([AliasedTicketResource::class]));
        config()->set('mcp-bridge.sources.filament.panel', 'aliased');
        config()->set('mcp-bridge.sources.filament.resources', [AliasedTicketResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets'], 'withhold' => $withhold]]);

        $input = $this->mcpTool('filament_list_tickets')->input->fields;

        expect($input['sort']->enum)->toBe($sorts)
            ->and(array_key_exists('search', $input))->toBe($search)
            ->and(array_key_exists('filter.state', $input))->toBe($filter);
    })->with([
        'nothing withheld' => [[], ['title', 'author.name', 'created_at', '-title', '-author.name', '-created_at'], true, true],
        'what the title is sorted and searched by' => [['notes'], ['author.name', 'created_at', '-author.name', '-created_at'], false, true],
        'what the author is sorted by' => [['author.email'], ['title', 'created_at', '-title', '-created_at'], true, true],
        'what the filter compares' => [['status'], ['title', 'author.name', 'created_at', '-title', '-author.name', '-created_at'], true, false],
    ]);

    it('takes no filter that compares a key inside a withheld column', function (array $withhold, array $security, bool $isOffered): void {
        app(PanelRegistry::class)->register(Panel::make()->id('aliased')->path('aliased')->resources([AliasedTicketResource::class]));
        config()->set('mcp-bridge.sources.filament.panel', 'aliased');
        config()->set('mcp-bridge.sources.filament.resources', [AliasedTicketResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets'], 'withhold' => $withhold]]);
        config()->set('mcp-bridge.security.withhold', $security);

        expect(array_key_exists('filter.city', $this->mcpTool('filament_list_tickets')->input->fields))->toBe($isOffered);
    })->with([
        'nothing of it withheld' => [['notes.street'], ['place.street'], true],
        'the column' => [['notes'], [], false],
        'the key' => [['notes.place.city'], [], false],
        'the column by security.withhold' => [[], ['data.notes'], false],
        'the key by security.withhold' => [[], ['city'], false],
    ]);

    it('offers nothing on a field withheld by the path the answer has it at', function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('aliased')->path('aliased')->resources([AliasedTicketResource::class]));
        config()->set('mcp-bridge.sources.filament.panel', 'aliased');
        config()->set('mcp-bridge.sources.filament.resources', [AliasedTicketResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']]]);
        config()->set('mcp-bridge.security.withhold', ['data.title', 'data.status']);

        $tool = $this->mcpTool('filament_list_tickets');

        expect($tool->input->fields['sort']->enum)->toBe(['author.name', 'created_at', '-author.name', '-created_at'])
            ->and($tool->input->fields)->not->toHaveKey('filter.state')
            ->and($tool->output?->fields)->toContain('author.name')->not->toContain('title');
    });

    it('takes no sort, search or filter that compares what the model hides, which no row carries', function (array $hides, array $shows, array $authorHides, array $sorts, bool $search, bool $filter): void {
        [HidingTicket::$hides, HidingTicket::$shows, HidingTicket::$authorHides] = [$hides, $shows, $authorHides];
        app(PanelRegistry::class)->register(Panel::make()->id('hiding')->path('hiding')->resources([HidingTicketResource::class]));
        config()->set('mcp-bridge.sources.filament.panel', 'hiding');
        config()->set('mcp-bridge.sources.filament.resources', [HidingTicketResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']]]);

        $input = $this->mcpTool('filament_list_hiding_tickets')->input->fields;

        // The one filter named after no attribute, so none it could be hidden as.
        expect($input)->toHaveKey('filter.trashed')
            ->and(array_values(array_filter($input['sort']->enum ?? [], fn (string $sort): bool => $sort[0] !== '-')))->toBe($sorts)
            ->and(array_key_exists('search', $input))->toBe($search)
            // Both compare the notes, this one a key inside them.
            ->and(array_key_exists('filter.city', $input))->toBe($search)
            ->and(array_key_exists('filter.state', $input))->toBe($filter);
    })->with([
        'nothing' => [[], [], [], ['title', 'author.name', 'created_at'], true, true],
        'what the title is sorted and searched by' => [['notes'], [], [], ['author.name', 'created_at'], false, true],
        'what the filter compares, by its table' => [['status'], [], [], ['title', 'author.name', 'created_at'], true, false],
        'the author' => [['author'], [], [], ['title', 'created_at'], true, true],
        'what the author is sorted by' => [[], [], ['email'], ['title', 'created_at'], true, true],
        'all it does not name as visible' => [[], ['title', 'created_at'], [], ['created_at'], false, false],
        'nothing compared, by naming all of it as visible' => [[], ['title', 'notes', 'status', 'author', 'created_at'], [], ['title', 'author.name', 'created_at'], true, true],
    ]);

    it('carries in each row the key its get takes, which is not always the model\'s', function (): void {
        app(PanelRegistry::class)->register(Panel::make()->id('keyed')->path('keyed')->resources([KeyedTicketResource::class]));
        config()->set('mcp-bridge.sources.filament.panel', 'keyed');
        config()->set('mcp-bridge.sources.filament.resources', [KeyedTicketResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']]]);
        $agent = ticketAgent();

        $row = $this->callMcpTool('filament_list_tickets', ['fields' => ['title']], $agent)->structured['data'][0];

        expect($row)->toBe(['notes' => 'Tray 2', 'title' => 'Printer jam'])
            ->and($this->callMcpTool('filament_get_ticket', ['notes' => $row['notes']], $agent)->structured['data']['title'] ?? null)->toBe('Printer jam');
    });

    it('serves two people in turn from one application, as an Octane worker does, without either taking the other\'s identity', function (): void {
        // A route that answers with whoever it ran as, beside the Filament tool.
        app('router')->get('api/v1/whoami', fn (): array => ['data' => ['id' => auth()->id()]]);
        $whoami = definition(name: 'whoami', target: new RouteTarget('GET', 'api/v1/whoami'), authority: new Authority(scopes: ['tickets:read']));
        $admin = ticketAgent();
        $member = ticketAgent(admin: false);
        $request = app('request');
        $panel = Filament::getCurrentPanel();
        $default = config('auth.defaults.guard');

        foreach ([$admin, $member, $admin, $member] as $person) {
            $list = $this->callMcpTool('filament_list_tickets', [], $person);
            $me = app(ToolRunner::class)->run(callTool($whoami, [], $person));

            // The member is refused by the policy each time: a panel guard
            // still holding the admin from the call before would let them in.
            expect($list->errorCode)->toBe($person->is($admin) ? null : 'MCP_BRIDGE_FORBIDDEN')
                ->and($me->structured['data']['id'] ?? null)->toBe($person->id)
                ->and(Auth::guard('web')->hasUser())->toBeFalse()
                ->and(Auth::guard('mcp-bridge')->hasUser())->toBeFalse()
                ->and(config('auth.defaults.guard'))->toBe($default)
                ->and(Filament::getCurrentPanel())->toBe($panel)
                ->and(app('request'))->toBe($request);
        }
    });
});

describe('declared on the resource', function (): void {
    /** @param list<class-string> $resources */
    function registerOpsPanelWith(array $resources): void
    {
        app(PanelRegistry::class)->register(Panel::make()->id('ops')->path('ops')->resources($resources));
    }

    beforeEach(function (): void {
        registerOpsPanelWith([TicketResource::class, DeclaredTicketResource::class, IgnoredTicketResource::class]);
        config()->set('mcp-bridge.sources.filament.resources', []);
    });

    it('serves a resource that opts itself in, with its settings as attributes, as its entry under resources would', function (): void {
        $declared = [asServedBy($this->mcpTool('filament_list_tickets'), TicketResource::class), asServedBy($this->mcpTool('filament_get_ticket'), TicketResource::class)];

        registerOpsPanelWith([TicketResource::class]);
        configureTickets(['scopes' => ['tickets:read'], 'abilities' => ['view-tickets'], 'withhold' => ['author.name', 'status'], 'confirm' => true, 'rate_limit' => '30/minute']);
        $this->refreshMcpTools();
        $configured = [asServedBy($this->mcpTool('filament_list_tickets'), TicketResource::class), asServedBy($this->mcpTool('filament_get_ticket'), TicketResource::class)];

        expect($declared[0]['groups'])->toBe(['support'])
            ->and($declared[0]['output']['fields'])->toBe(['id', 'title', 'internal_code', 'created_at', 'internal_note'])
            ->and($declared[0]['authority']['confirm'])->toBeTrue()
            ->and([...$declared[0], 'groups' => []])->toBe($configured[0])
            ->and([...$declared[1], 'groups' => []])->toBe($configured[1]);
    });

    it('lets #[McpIgnore] win over its own #[McpTool], an entry listing it, and expose = all', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [IgnoredTicketResource::class => ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']]]);
        $ids = fn (): array => [...collect($this->mcpTools()->definitions)->pluck('candidateId')->all(), ...array_keys($this->mcpTools()->refusals)];

        expect(array_filter($ids(), fn (string $id): bool => str_contains($id, IgnoredTicketResource::class)))->toBe([]);

        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
        $this->refreshMcpTools();

        expect(array_filter($ids(), fn (string $id): bool => str_contains($id, IgnoredTicketResource::class)))->toBe([]);
    });

    it('adds an entry to the attributes: the lists add up, its rate limit wins, and it never takes a confirmation away', function (): void {
        configureTickets(['abilities' => ['audit-tickets'], 'withhold' => ['secret'], 'confirm' => false, 'rate_limit' => '5/minute']);
        config()->set('mcp-bridge.sources.filament.resources', [DeclaredTicketResource::class => config('mcp-bridge.sources.filament.resources')[TicketResource::class]]);
        Gate::define('audit-tickets', fn (Authenticatable $user): bool => true);

        $list = $this->mcpTool('filament_list_tickets');

        expect($list->authority->abilities)->toBe(['view-tickets', 'audit-tickets'])
            ->and($list->authority->confirm)->toBeTrue()
            ->and($list->limits->rateLimit)->toBe('5/minute')
            ->and($list->output?->fields)->toBe(['id', 'title', 'internal_code', 'created_at', 'internal_note']);
    });

    it('refuses a resource that opts itself in without a scope and an ability, as a listed one is', function (): void {
        registerOpsPanelWith([OptedInTicketResource::class]);

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.OptedInTicketResource::class.':list'][0]->message)
            ->toContain('needs both #[McpScope] and #[McpAbility]');
    });

    it('withholds under expose = all what a resource that only withholds names, behind the default authority', function (): void {
        registerOpsPanelWith([WithheldTicketResource::class]);
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);

        $list = $this->mcpTool('filament_list_tickets');

        expect($list->output?->fields)->toContain('title')->not->toContain('secret')
            ->and($list->authority->scopes)->toBe(['panel:read']);
    });

    it('compiles what its attributes withhold into the target, since a call reads no attributes', function (): void {
        expect($this->mcpTool('filament_get_ticket')->target->toArray()['withhold'] ?? null)->toBe(['author.name', 'status']);
    });

    it('lints a refused resource that declares itself as an error, and an attribute it does not read as a warning', function (): void {
        app(PanelRegistry::class)->register(
            Panel::make()->id('ops')->path('ops')->tenant(PanelUser::class)->resources([DeclaredTicketResource::class]),
        );

        expect(collect(app(Linter::class)->lint(only: 'filament'))->firstWhere('subject', 'filament:'.DeclaredTicketResource::class.':list')?->level)->toBe('error');

        registerOpsPanelWith([LoudTicketResource::class]);
        $unread = collect(app(Linter::class)->lint(only: 'filament'))->where('code', 'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE')->pluck('message')->all();

        expect($unread)->toHaveCount(2)
            ->and($unread)->toContain('#[McpTimeout] is not read on a Filament resource, so it changes nothing here.')
            ->and(implode(' ', $unread))->toContain('#[McpTool] on a Filament resource only opts it in');
    });
});

describe('several panels', function (): void {
    /**
     * A second panel beside `ops`, with resources of its own.
     *
     * @param  list<class-string>  $resources
     */
    function registerFrontPanelWith(array $resources): void
    {
        app(PanelRegistry::class)->register(Panel::make()->id('front')->path('front')->resources($resources));
    }

    function exposeEveryTicketResource(): void
    {
        config()->set('mcp-bridge.sources.filament.resources', []);
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
    }

    it('serves every resource of every panel it names, a later panel\'s named for that panel, and renames nothing of the first', function (): void {
        registerFrontPanelWith([WithheldTicketResource::class]);
        exposeEveryTicketResource();
        $alone = $this->mcpTool('filament_list_tickets')->toArray();

        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'front']);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_list_tickets')->toArray())->toBe($alone)
            ->and($this->mcpTool('filament_list_front_tickets')->target->toArray())->toMatchArray(['resource' => WithheldTicketResource::class, 'panel' => 'front'])
            ->and($this->mcpTool('filament_get_front_ticket')->description)->toContain('with what the front panel shows on its page.');
    });

    it('lets a resource of any panel it names opt itself in, and of no other', function (): void {
        registerFrontPanelWith([DeclaredTicketResource::class]);
        config()->set('mcp-bridge.sources.filament.resources', []);

        expect($this->mcpTools()->names())->not->toContain('filament_list_tickets', 'filament_list_front_tickets');

        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'front']);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_list_front_tickets')->authority->scopes)->toBe(['tickets:read'])
            ->and($this->mcpTools()->names())->not->toContain('filament_list_tickets');
    });

    it('serves a resource two panels register through each, the first under the id and names it always had', function (): void {
        registerFrontPanelWith([TicketResource::class]);
        $alone = $this->mcpTool('filament_list_tickets')->toArray();

        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'front']);
        $this->refreshMcpTools();
        $front = $this->mcpTool('filament_list_front_tickets');

        expect($this->mcpTool('filament_list_tickets')->toArray())->toBe($alone)
            ->and($front->candidateId)->toBe('filament:'.TicketResource::class.'@front:list')
            ->and($front->target->toArray())->toMatchArray(['resource' => TicketResource::class, 'panel' => 'front'])
            // One entry is the class's, so both servings answer to it.
            ->and($front->authority->scopes)->toBe(['tickets:read'])
            ->and($front->authority->abilities)->toBe(['view-tickets']);
    });

    it('serves a resource only through the panels its entry names, in the entry\'s order', function (): void {
        registerFrontPanelWith([TicketResource::class]);
        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'front']);
        $entry = ['scopes' => ['tickets:read'], 'abilities' => ['view-tickets']];

        config()->set('mcp-bridge.sources.filament.resources', [TicketResource::class => [...$entry, 'panel' => 'front']]);

        expect($this->mcpTools()->names())->toContain('filament_list_front_tickets')->not->toContain('filament_list_tickets')
            ->and($this->mcpTool('filament_list_front_tickets')->candidateId)->toBe('filament:'.TicketResource::class.':list');

        config()->set('mcp-bridge.sources.filament.resources', [TicketResource::class => [...$entry, 'panel' => ['front', 'ops']]]);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_list_front_tickets')->candidateId)->toBe('filament:'.TicketResource::class.':list')
            ->and($this->mcpTool('filament_list_tickets')->candidateId)->toBe('filament:'.TicketResource::class.'@ops:list');
    });

    it('lets a panel\'s own entry say how that panel is served, over what the source says', function (): void {
        registerFrontPanelWith([WithheldTicketResource::class]);
        config()->set('mcp-bridge.sources.filament.resources', []);
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);
        config()->set('mcp-bridge.servers.helpdesk', ['groups' => ['helpdesk']]);
        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'front' => [
            'expose' => 'all',
            'authority' => 'resource',
            'scopes' => ['read' => 'front:read'],
            'rate_limit' => ['read' => '7/minute'],
            'prefix' => 'desk',
            'group' => 'helpdesk',
        ]]);

        $list = $this->mcpTool('filament_list_desk_tickets');

        // The source says `listed`, so the first panel serves nothing nobody listed.
        expect($this->mcpTools()->names())->not->toContain('filament_list_tickets', 'filament_list_front_tickets')
            ->and($list->target->toArray()['panel'])->toBe('front')
            ->and($list->authority->scopes)->toBe(['front:read'])
            ->and($list->authority->abilities)->toBe([FilamentExecutor::ACCESS.','.WithheldTicketResource::class])
            ->and($list->limits->rateLimit)->toBe('7/minute')
            ->and($list->groups)->toContain('helpdesk')
            ->and($list->server)->toBe('helpdesk');
    });

    it('lints a scope a panel that exposes everything leaves unset, naming the panel\'s own entry', function (): void {
        registerFrontPanelWith([WithheldTicketResource::class]);
        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'front' => ['expose' => 'all', 'scopes' => ['read' => 'front:read', 'write' => null]]]);

        expect(collect(app(Linter::class)->lint())->where('code', 'MCP_BRIDGE_LINT_FILAMENT_SCOPE')->pluck('subject')->all())
            ->toBe(['sources.filament.panel.front.scopes.write']);
    });

    it('never widens on a panel entry it cannot read, and names a later panel\'s tools bare when its prefix is empty', function (): void {
        registerFrontPanelWith([WithheldTicketResource::class]);
        exposeEveryTicketResource();
        config()->set('mcp-bridge.sources.filament.panel', ['admin', 'front' => ['expose' => 'ALL', 'prefix' => '']]);

        expect($this->mcpTools()->names())->not->toContain('filament_list_tickets', 'filament_list_front_tickets');

        config()->set('mcp-bridge.sources.filament.panel', ['admin', 'front' => ['prefix' => '', 'rate_limit' => ['hourly' => '9/minute']]]);
        $this->refreshMcpTools();

        expect($this->mcpTools()->names())->not->toContain('filament_list_tickets')
            ->and($this->mcpTools()->refusals['filament:'.WithheldTicketResource::class.':list'][0]->message)->toContain('whose rate_limit is neither a rate nor a rate for read and for write');

        config()->set('mcp-bridge.sources.filament.panel', ['admin', 'front' => ['prefix' => '']]);
        $this->refreshMcpTools();

        expect($this->mcpTool('filament_list_tickets')->target->toArray()['panel'])->toBe('front');
    });

    it('refuses a resource none of its panels registers, naming them all, and reads an empty list as no panel', function (): void {
        registerFrontPanelWith([]);
        $refusal = fn (): string => app(ManifestCompiler::class)->compile()->refusals['filament:'.TicketResource::class.':list'][0]->message;

        config()->set('mcp-bridge.sources.filament.panel', ['admin', 'front']);
        expect($refusal())->toContain('is not registered on any of the [admin], [front] panels');

        config()->set('mcp-bridge.sources.filament.panel', ['missing', 'gone']);
        expect($refusal())->toContain('is read through the panels [missing], [gone], none of which is registered');

        config()->set('mcp-bridge.sources.filament.panel', []);
        expect($refusal())->toContain('has no panel to be read through');
    });

    it('runs a later panel\'s tool inside that panel, behind its own door', function (): void {
        Auth::shouldUse('mcp-bridge');
        registerFrontPanelWith([WithheldTicketResource::class]);
        exposeEveryTicketResource();
        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'front']);

        $author = ticketAgent(scopes: ['panel:read']);
        DB::table('tickets')->insert(['id' => 1, 'title' => 'Printer jam', 'author_id' => $author->id]);

        // Every question the call asks, with the panel it was asked in.
        $asked = [];
        Gate::before(function () use (&$asked): void {
            $asked[] = Filament::getCurrentPanel()?->getId();
        });

        expect(array_column(listed($this->callMcpTool('filament_list_front_tickets', [], $author)), 'title'))->toBe(['Printer jam'])
            ->and($asked)->toContain('front')->not->toContain('ops')
            ->and($this->callMcpTool('filament_list_front_tickets', [], ticketAgent(panelAccess: false, scopes: ['panel:read']))->text)->toContain('may not use this panel');
    });

    it('lists a panel\'s tools only for someone that panel lets in, asking each panel once', function (): void {
        registerFrontPanelWith([WithheldTicketResource::class]);
        exposeEveryTicketResource();
        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'front']);

        $user = OpsOnlyUser::query()->create(['name' => 'Ops', 'email' => 'ops@example.com', 'password' => 'x', 'is_admin' => true]);
        $user = $user->withMcpToken($user->createMcpToken('agent', ['panel:read'])->accessToken);
        $gate = app(AuthorizesTools::class);
        OpsOnlyUser::$asked = 0;

        $listed = array_map(
            fn (ToolDefinition $definition): string => $definition->name,
            array_filter($this->mcpTools()->definitions, fn (ToolDefinition $definition): bool => $gate->visible($definition, $user)),
        );

        expect($listed)->toContain('filament_list_tickets', 'filament_get_ticket')
            ->not->toContain('filament_list_front_tickets', 'filament_get_front_ticket')
            ->and(OpsOnlyUser::$asked)->toBe(2)
            // The call still meets the door itself: a list is not what keeps anyone out.
            ->and($this->callMcpTool('filament_list_front_tickets', [], $user)->text)->toContain('may not use this panel');
    });

    it('tells the doctor every panel it reads through, each one it cannot find, and a list that names none', function (): void {
        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'admin']);
        expect(app(Checkup::class)->filament()?->ok)->toBeTrue()
            ->and(app(Checkup::class)->filament()?->detail)->toBe('the [ops], [admin] panels');

        config()->set('mcp-bridge.sources.filament.panel', ['ops', 'missing']);
        expect(app(Checkup::class)->filament()?->ok)->toBeFalse()
            ->and(app(Checkup::class)->filament()?->detail)->toContain('register the [missing] panel');

        config()->set('mcp-bridge.sources.filament.panel', []);
        expect(app(Checkup::class)->filament()?->ok)->toBeFalse();
    });
});

/** @return list<array<string, mixed>> */
function listed(ToolResult $result): array
{
    $data = $result->structured['data'] ?? [];

    return is_array($data) ? array_values($data) : [];
}
