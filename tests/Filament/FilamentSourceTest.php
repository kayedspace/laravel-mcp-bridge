<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Data\Authority;
use KayedSpace\McpBridge\Data\RouteTarget;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Doctor\Checkup;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ReplyLogResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TicketResource;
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

    it('reads the list from the table, leaving out what only a request can decide', function (): void {
        $candidate = collect(app(ManifestCompiler::class)->compile()->definitions)
            ->firstWhere('name', 'filament_list_tickets');

        expect($candidate?->output?->fields)->toBe(['id', 'title', 'status', 'author.name', 'secret', 'created_at'])
            ->and(array_keys($candidate?->input->fields ?? []))->toEqualCanonicalizing(['page', 'per_page', 'search']);
    });

    it('reads one record from the infolist, through its layout and into repeated entries', function (): void {
        expect($this->mcpTool('filament_get_ticket')->output?->fields)
            ->toBe(['id', 'title', 'notes', 'author.name', 'author', 'replies.body'])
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
            ->toContain('notes: it is hidden')
            ->toContain('internal_code: its visibility is decided per request')
            ->toContain('summary: its value is computed by a closure')
            ->toContain('replies_count: its value is an aggregate')
            ->toContain('internal_note: its visibility is decided per request')
            ->toContain('photo: it shows an image')
            ->and($notes['filament:'.TicketResource::class.':get']->message)
            ->toContain('photo: it shows an image')
            ->toContain('internal_code: its visibility is decided per request')
            ->toContain('reply_summary: its value is computed by a closure')
            ->toContain('email: it sits in a layout component that reads another record');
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
            ->and(listed($result)[0])->not->toHaveKeys(['secret', 'notes', 'internal_code', 'summary']);
    });

    it('never reads a field the resource withholds, and leaves out one withheld or redacted everywhere', function (): void {
        configureTickets(['scopes' => ['tickets:read'], 'abilities' => ['view-tickets'], 'withhold' => ['status', 'id']]);
        config()->set('mcp-bridge.security.withhold', ['name']);
        config()->set('mcp-bridge.security.redact', ['title']);

        $list = listed($this->callMcpTool('filament_list_tickets', [], ticketAgent()))[0];
        $get = $this->callMcpTool('filament_get_ticket', ['id' => 1], ticketAgent())->structured['data'] ?? [];

        // The key stays: a list row without it could not be read again.
        expect($this->mcpTool('filament_list_tickets')->output?->fields)->not->toContain('status')->toContain('id')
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

/** @return list<array<string, mixed>> */
function listed(ToolResult $result): array
{
    $data = $result->structured['data'] ?? [];

    return is_array($data) ? array_values($data) : [];
}
