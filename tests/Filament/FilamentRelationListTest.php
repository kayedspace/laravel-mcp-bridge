<?php

declare(strict_types=1);

use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Lint\Finding;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\DeclaredProjectResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderNote;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderNoteResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderPolicy;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ManageOrderNotes;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\RelationManagers\NotesRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Person;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PersonResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Project;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers\MembersRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers\TasksRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Task;

/** The authority every tool here gets, unless a test says otherwise. */
const PROJECT_AUTHORITY = ['scopes' => ['projects'], 'abilities' => ['see-projects']];

/** @param array<class-string, array<string, mixed>> $relations */
function serveRelations(array $relations): void
{
    config()->set('mcp-bridge.sources.filament.relations', $relations);
    test()->refreshMcpTools();
}

/** @param array<class-string, array<string, mixed>> $actions */
function serveRelatedActions(array $actions): void
{
    config()->set('mcp-bridge.sources.filament.actions', $actions);
    test()->refreshMcpTools();
}

/** @param list<string> $scopes */
function projectAgent(bool $admin = true, array $scopes = ['projects']): PanelUser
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

/** @return list<array<string, mixed>> */
function relatedRows(ToolResult $result): array
{
    return $result->structured['data'] ?? test()->fail((string) json_encode($result->structured ?? $result->text));
}

/** @param array<string, string> $members each person's role by their name */
function project(string $name, array $members = []): Project
{
    $project = Project::query()->create(['name' => $name]);

    foreach ($members as $person => $role) {
        $project->members()->attach(
            Person::query()->firstOrCreate(['name' => $person], ['email' => strtolower($person).'@example.com', 'salary' => strlen($person) * 1000]),
            ['role' => $role, 'token' => 'secret-token'],
        );
    }

    return $project;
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
    Schema::create('projects', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->boolean('hidden')->default(false);
        $table->timestamps();
    });
    Schema::create('people', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->nullable();
        $table->unsignedInteger('salary')->default(0);
        $table->timestamps();
    });
    Schema::create('memberships', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('project_id');
        $table->foreignId('person_id');
        $table->string('role')->nullable();
        $table->string('token')->nullable();
    });
    Schema::create('tasks', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('project_id')->nullable();
        $table->string('title');
        $table->boolean('done')->default(false);
        $table->timestamps();
    });

    createTokensTable();
    createAuditTable();

    config()->set('auth.providers.users.model', PanelUser::class);
    config()->set('mcp-bridge.sources.filament.enabled', true);
    config()->set('mcp-bridge.sources.filament.panel', 'works');
    Gate::define('see-projects', fn (Authenticatable $user): bool => true);

    app(PanelRegistry::class)->register(
        Panel::make()->id('works')->path('works')->resources([ProjectResource::class, OrderResource::class]),
    );

    require dirname(__DIR__, 2).'/vendor/filament/filament/routes/web.php';
    app('router')->getRoutes()->refreshNameLookups();
});

afterEach(function (): void {
    // Runs for a skipped test too, and these extend classes Filament has.
    if (! class_exists(Panel::class)) {
        return;
    }

    MembersRelationManager::$twice = false;
    MembersRelationManager::skipAuthorization(false);
    Person::$hides = [];
    MembersRelationManager::$linkedResource = null;
    NotesRelationManager::$linkedResource = null;
    ManageOrderNotes::$linkedResource = null;
});

describe('discovery', function (): void {
    it('is off until an entry names the table, and then compiles as a read of its own', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [ProjectResource::class => PROJECT_AUTHORITY]);

        $this->assertToolMissing('filament_list_project_related_members');

        serveRelations([ProjectResource::class => ['view:members' => ['scopes' => ['people:read'], 'abilities' => ['see-people']]]]);
        $tool = $this->mcpTool('filament_list_project_related_members');

        expect($tool->candidateId)->toBe('filament:'.ProjectResource::class.':list:view:members')
            ->and($tool->safety->readOnly)->toBeTrue()
            ->and($tool->authority->scopes)->toBe(['people:read'])
            ->and($tool->authority->abilities)->toBe(['see-people'])
            ->and($tool->target->toArray())->toBe([
                'type' => 'filament_relation',
                'resource' => ProjectResource::class,
                'panel' => 'works',
                'page' => 'view',
                'relation' => 'members',
            ])
            ->and($tool->description)->toContain("List one project's members, as the members table on its view page in the works panel shows them");
    });

    it('names the input a row\'s key goes to only where a tool it serves takes it', function (array $actions, bool $named, string $destructive = 'confirm'): void {
        config()->set('mcp-bridge.security.destructive', $destructive);
        serveRelations([ProjectResource::class => ['view:tasks' => PROJECT_AUTHORITY]]);
        serveRelatedActions([ProjectResource::class => $actions]);

        $description = $this->mcpTool('filament_list_project_related_tasks')->description;

        $named
            ? expect($description)->toContain('A tool that acts on one of them takes its id as task_id.')
            : expect($description)->not->toContain('task_id');
    })->with([
        'no action at all' => [[], false],
        'one on a row' => [['view:tasks:dissociate' => PROJECT_AUTHORITY], true],
        'one on a row, on another page' => [['edit:tasks:dissociate' => PROJECT_AUTHORITY], true],
        'one that is switched off' => [['view:tasks:dissociate' => [...PROJECT_AUTHORITY, 'exclude' => true]], false],
        'one in the table\'s header' => [['view:tasks:associate' => PROJECT_AUTHORITY], false],
        'one that is refused for its missing ability' => [['view:tasks:dissociate' => ['scopes' => ['projects']]], false],
        'a destructive one where none is served' => [['view:tasks:dissociate' => PROJECT_AUTHORITY], false, 'deny'],
        'one on the rows of another relationship' => [['view:members:detach' => PROJECT_AUTHORITY], false],
    ]);

    it('serves no list of an excluded resource, one its entry names included', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [ProjectResource::class => ['exclude' => true]]);
        serveRelations([ProjectResource::class => ['view:tasks' => PROJECT_AUTHORITY]]);

        $this->assertToolMissing('filament_list_project_related_tasks');
    });

    it('names it for a relationship of two words, as the action takes it', function (): void {
        $relationship = new ReflectionProperty(TasksRelationManager::class, 'relationship');
        $relationship->setValue(null, 'openTasks');

        try {
            serveRelations([ProjectResource::class => ['view:openTasks' => PROJECT_AUTHORITY]]);
            serveRelatedActions([ProjectResource::class => ['view:openTasks:dissociate' => PROJECT_AUTHORITY]]);

            expect($this->mcpTool('filament_list_project_related_open_tasks')->description)->toContain('takes its id as open_task_id.')
                ->and($this->mcpTool('filament_dissociate_project_open_tasks')->input->fields)->toHaveKey('open_task_id');

            $project = Project::query()->create(['name' => 'Bridge']);
            $task = Task::query()->create(['title' => 'Paint', 'project_id' => $project->id, 'done' => false]);
            $result = $this->confirmMcpTool('filament_dissociate_project_open_tasks', ['id' => $project->id, 'open_task_id' => $task->id], projectAgent());

            expect($result->isError)->toBeFalse($result->text)
                ->and($task->refresh()->project_id)->toBeNull();
        } finally {
            $relationship->setValue(null, 'tasks');
        }
    });

    it('names it on a page that manages related records', function (): void {
        $authority = ['scopes' => ['orders:write'], 'abilities' => ['see-projects']];
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => $authority]);
        serveRelations([OrderResource::class => ['notes:table' => $authority]]);

        expect($this->mcpTool('filament_list_order_related_notes')->description)->not->toContain('note_id');

        serveRelatedActions([OrderResource::class => ['notes:table:pin' => $authority]]);

        expect($this->mcpTool('filament_list_order_related_notes')->description)->toContain('takes its id as note_id.');
    });

    it('names a row\'s key as every other input is named', function (): void {
        expect(FilamentActionRunner::relatedKeyName('slotRules', new Person))->toBe('slot_rule_id')
            ->and(FilamentActionRunner::relatedKeyName('members', new Person))->toBe('member_id');
    });

    it('takes the owner, and the search, sort, tab, filters and fields of the table', function (): void {
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);
        $input = $this->mcpTool('filament_list_project_related_members')->input->fields;

        expect(array_keys($input))->toEqualCanonicalizing(['id', 'page', 'per_page', 'search', 'sort', 'tab', 'filter.role', 'fields', 'fields.*'])
            ->and($input['id']->required)->toBeTrue()
            ->and($input['id']->description)->toBe('Which project whose members to list.')
            ->and($input['sort']->enum)->toBe(['name', 'salary', '-name', '-salary'])
            ->and($input['tab']->enum)->toBe(['all', 'leads'])
            ->and($input['filter.role']->enum)->toBe(['lead', 'guest']);
    });

    it('is refused without both a scope and an ability', function (): void {
        serveRelations([ProjectResource::class => ['view:members' => ['scopes' => ['projects']], 'edit:members' => []]]);

        $this->assertToolMissing('filament_list_project_related_members')
            ->assertToolRefused('filament:'.ProjectResource::class.':list:view:members', 'MCP_BRIDGE_SOURCE_REFUSED');
    });

    it('is refused for a table no page shows', function (string $entry, string $reason): void {
        serveRelations([ProjectResource::class => [$entry => PROJECT_AUTHORITY]]);

        $refusals = $this->mcpTools()->refusals['filament:'.ProjectResource::class.":list:{$entry}"] ?? [];

        expect($refusals)->toHaveCount(1)
            ->and($refusals[0]->message)->toContain($reason);
    })->with([
        'an entry of one part' => ['members', 'which is not <page>:<relationship>'],
        'a relationship with no manager' => ['view:invoices', 'invoices'],
        'a page that manages nothing' => ['view:table', 'view'],
        'a page the resource has not' => ['audit:members', 'audit'],
    ]);

    it('keeps clear of the name of the related resource\'s own list', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => PROJECT_AUTHORITY, OrderNoteResource::class => PROJECT_AUTHORITY]);
        serveRelations([OrderResource::class => ['view:notes' => PROJECT_AUTHORITY]]);

        $names = array_map(fn ($tool) => $tool->name, $this->mcpTools()->definitions);

        expect($names)->toContain('filament_list_orders', 'filament_list_order_related_notes')
            ->and(array_unique($names))->toBe($names);
    });

    it('survives the compiled manifest', function (): void {
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);
        $tool = $this->mcpTool('filament_list_project_related_members');
        app(ManifestRepository::class)->write(app(ManifestCompiler::class)->compile()->definitions);
        app()->forgetInstance(ManifestRepository::class);

        expect(app(ManifestRepository::class)->find($tool->name)?->target)->toEqual($tool->target);
    });
});

describe('reading', function (): void {
    it('answers the owner\'s records alone, each with its key', function (): void {
        $ours = project('Ours', ['Ada' => 'lead', 'Ben' => 'guest']);
        project('Theirs', ['Cat' => 'lead', 'Ben' => 'lead']);
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);

        $rows = relatedRows($this->callMcpTool('filament_list_project_related_members', ['id' => $ours->id], projectAgent()));

        expect($rows)->toBe([
            ['id' => 1, 'name' => 'Ada', 'salary' => 3000, 'pivot.role' => 'lead'],
            ['id' => 2, 'name' => 'Ben', 'salary' => 3000, 'pivot.role' => 'guest'],
        ]);
    });

    it('does not find an owner the resource does not show', function (): void {
        $project = project('Hidden', ['Ada' => 'lead']);
        $project->update(['hidden' => true]);
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);

        $result = $this->callMcpTool('filament_list_project_related_members', ['id' => $project->id], projectAgent());

        expect($result->isError)->toBeTrue()
            ->and(json_encode($result->structured))->not->toContain('Ada');
    });

    it('is refused to someone the manager, or the page, does not show itself to', function (string $entry): void {
        $clerk = projectAgent(admin: false);
        $order = Order::query()->create(['user_id' => $clerk->id, 'title' => 'Order']);
        $order->notes()->create(['body' => 'Fragile']);
        serveRelations([OrderResource::class => [$entry => PROJECT_AUTHORITY]]);

        $refused = $this->callMcpTool('filament_list_order_related_notes', ['id' => $order->id], $clerk);
        $admin = projectAgent();

        expect($refused->isError)->toBeTrue()
            ->and(json_encode($refused->structured))->not->toContain('Fragile')
            ->and(relatedRows($this->callMcpTool('filament_list_order_related_notes', ['id' => $order->id], $admin)))->toBe([['id' => 1, 'body' => 'Fragile']]);
    })->with(['view:notes', 'notes:table']);

    it('is refused where the page itself leaves the manager out, though the resource registers it', function (): void {
        $project = project('Ours');
        $project->tasks()->create(['title' => 'Open']);
        serveRelations([ProjectResource::class => ['edit:tasks' => PROJECT_AUTHORITY]]);

        $result = $this->callMcpTool('filament_list_project_related_tasks', ['id' => $project->id], projectAgent());

        expect($result->isError)->toBeTrue()
            ->and($result->structured['message'] ?? $result->text)->toContain('does not show these related records');
    });

    it('keeps what the table\'s own query leaves out, on the page that manages the records', function (): void {
        $admin = projectAgent();
        $order = Order::query()->create(['user_id' => $admin->id, 'title' => 'Order']);
        $order->notes()->createMany([['body' => 'Fragile'], ['body' => 'private']]);
        serveRelations([OrderResource::class => ['notes:table' => PROJECT_AUTHORITY]]);

        expect(array_column(relatedRows($this->callMcpTool('filament_list_order_related_notes', ['id' => $order->id], $admin)), 'body'))->toBe(['Fragile']);
    });

    it('keeps the properties the resource gives its manager', function (): void {
        $project = project('Ours');
        $project->tasks()->createMany([['title' => 'Open', 'done' => false], ['title' => 'Closed', 'done' => true]]);
        serveRelations([ProjectResource::class => ['view:tasks' => PROJECT_AUTHORITY]]);

        expect(array_column(relatedRows($this->callMcpTool('filament_list_project_related_tasks', ['id' => $project->id], projectAgent())), 'title'))->toBe(['Open']);
    });

    it('searches, sorts, filters, reads a tab and pages within the owner', function (array $arguments, array $names): void {
        $project = project('Ours', ['Ada' => 'lead', 'Benedict' => 'guest', 'Cat' => 'lead']);
        project('Theirs', ['Adam' => 'lead']);
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);

        $rows = relatedRows($this->callMcpTool('filament_list_project_related_members', ['id' => $project->id, ...$arguments], projectAgent()));

        expect(array_column($rows, 'name'))->toBe($names);
    })->with([
        'search' => [['search' => 'ad'], ['Ada']],
        'sort' => [['sort' => '-name'], ['Cat', 'Benedict', 'Ada']],
        'filter' => [['filter' => ['role' => 'guest']], ['Benedict']],
        'tab' => [['tab' => 'leads'], ['Ada', 'Cat']],
        'page' => [['per_page' => 2, 'page' => 2], ['Cat']],
    ]);

    it('sends the fields asked for, a column toggled off among them only when it is named', function (): void {
        $project = project('Ours', ['Ada' => 'lead']);
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);

        expect(relatedRows($this->callMcpTool('filament_list_project_related_members', ['id' => $project->id, 'fields' => ['email', 'pivot.role']], projectAgent())))
            ->toBe([['id' => 1, 'email' => 'ada@example.com', 'pivot.role' => 'lead']]);
    });

    it('asks a column\'s own rule of the person calling', function (): void {
        $project = project('Ours', ['Ada' => 'lead']);
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);
        $clerk = projectAgent(admin: false);

        $rows = relatedRows($this->callMcpTool('filament_list_project_related_members', ['id' => $project->id], $clerk));
        $asked = $this->callMcpTool('filament_list_project_related_members', ['id' => $project->id, 'fields' => ['salary']], $clerk);
        $sorted = $this->callMcpTool('filament_list_project_related_members', ['id' => $project->id, 'sort' => 'salary'], $clerk);

        expect($rows[0])->not->toHaveKey('salary')
            ->and($asked->isError)->toBeTrue()
            ->and($sorted->isError)->toBeTrue();
    });

    it('never sends what the link\'s own model hides', function (): void {
        $project = project('Ours', ['Ada' => 'lead']);
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);

        $answer = json_encode($this->callMcpTool('filament_list_project_related_members', ['id' => $project->id], projectAgent())->structured);

        expect($answer)->not->toContain('secret-token')
            ->and($this->mcpTool('filament_list_project_related_members')->input->fields['fields.*']->enum)->not->toContain('pivot.token')->not->toContain('token');
    });

    it('carries the key of the link where a record can be here twice, which its actions take', function (): void {
        MembersRelationManager::$twice = true;
        // Another project's first, so a link's key is never a person's by chance.
        project('Theirs', ['Ada' => 'lead', 'Ben' => 'lead']);
        $project = project('Ours', ['Ada' => 'lead']);
        $project->members()->attach(1, ['role' => 'guest']);
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);
        serveRelatedActions([ProjectResource::class => ['edit:members:detach' => PROJECT_AUTHORITY]]);
        $agent = projectAgent();

        $rows = relatedRows($this->callMcpTool('filament_list_project_related_members', ['id' => $project->id], $agent));

        expect(array_column($rows, 'member_id'))->toBe([3, 4])
            ->and(array_column($rows, 'id'))->toBe([1, 1]);

        $detached = $this->confirmMcpTool('filament_detach_project_members', ['id' => $project->id, 'member_id' => $rows[1]['member_id']], $agent);

        expect($detached->isError)->toBeFalse()
            ->and(DB::table('memberships')->pluck('id')->all())->toBe([1, 2, 3]);
    });
});

describe('what is withheld', function (): void {
    it('leaves out a field its entry, the related resource or the owner withholds', function (array $resources, array $entry): void {
        NotesRelationManager::$linkedResource = OrderNoteResource::class;
        $admin = projectAgent();
        $order = Order::query()->create(['user_id' => $admin->id, 'title' => 'Order']);
        $order->notes()->create(['body' => 'Fragile']);
        config()->set('mcp-bridge.sources.filament.resources', $resources);
        serveRelations([OrderResource::class => ['view:notes' => [...PROJECT_AUTHORITY, ...$entry]]]);

        expect(json_encode($this->callMcpTool('filament_list_order_related_notes', ['id' => $order->id], $admin)->structured))->not->toContain('Fragile');
    })->with([
        'the entry' => [[], ['withhold' => ['body']]],
        'the related resource' => [[OrderNoteResource::class => [...PROJECT_AUTHORITY, 'withhold' => ['body']]], []],
        'the owner, through the relationship' => [[OrderResource::class => [...PROJECT_AUTHORITY, 'withhold' => ['notes.body']]], []],
    ]);

    it('names no field that is withheld or redacted everywhere', function (): void {
        config()->set('mcp-bridge.security.withhold', ['pivot.role']);
        config()->set('mcp-bridge.security.redact', ['salary']);
        serveRelations([ProjectResource::class => ['view:members' => PROJECT_AUTHORITY]]);

        expect($this->mcpTool('filament_list_project_related_members')->output?->fields)->toContain('id', 'name')->not->toContain('pivot.role')->not->toContain('salary');
    });

    it('tells an action on a related record what its list keeps from agents', function (array $resources, array $entry): void {
        serveRelations([OrderResource::class => ['edit:notes' => [...PROJECT_AUTHORITY, ...$entry]]]);
        NotesRelationManager::$linkedResource = OrderNoteResource::class;
        config()->set('mcp-bridge.sources.filament.resources', $resources);
        config()->set('mcp-bridge.sources.filament.actions', [OrderResource::class => ['edit:notes:reword' => PROJECT_AUTHORITY]]);
        $this->refreshMcpTools();

        expect(collect($this->mcpTools()->definitions)->firstWhere('candidateId', 'filament:'.OrderResource::class.':edit:notes:reword')?->target->withhold)->toContain('body');
    })->with([
        'the entry' => [[], ['withhold' => ['body']]],
        'the related resource' => [[OrderNoteResource::class => [...PROJECT_AUTHORITY, 'withhold' => ['body']]], []],
        'the owner, through the relationship' => [[OrderResource::class => [...PROJECT_AUTHORITY, 'withhold' => ['notes.body']]], []],
    ]);

    it('is refused for a relationship the owner withholds', function (): void {
        config()->set('mcp-bridge.sources.filament.resources', [OrderResource::class => [...PROJECT_AUTHORITY, 'withhold' => ['notes']]]);
        serveRelations([OrderResource::class => ['view:notes' => PROJECT_AUTHORITY]]);

        $this->assertToolMissing('filament_list_order_related_notes')
            ->assertToolRefused('filament:'.OrderResource::class.':list:view:notes', 'MCP_BRIDGE_SOURCE_REFUSED');
    });

    it('takes no search, sort or filter that would tell a withheld field', function (): void {
        serveRelations([ProjectResource::class => ['view:members' => [...PROJECT_AUTHORITY, 'withhold' => ['name', 'salary']]]]);

        expect(array_keys($this->mcpTool('filament_list_project_related_members')->input->fields))->not->toContain('search', 'sort');
    });

    it('takes no filter that would tell a withheld field of the link', function (array $resources, array $withhold): void {
        config()->set('mcp-bridge.sources.filament.resources', $resources);
        serveRelations([ProjectResource::class => ['view:members' => [...PROJECT_AUTHORITY, 'withhold' => $withhold]]]);
        $tool = $this->mcpTool('filament_list_project_related_members');

        expect($tool->input->fields['fields.*']->enum)->not->toContain('pivot.role')
            ->and(array_keys($tool->input->fields))->not->toContain('filter.role');
    })->with([
        'by the entry' => [[], ['pivot.role']],
        'by the entry, as Filament selects it onto the person' => [[], ['role']],
        'by the entry, by its table' => [[], ['memberships.role']],
        'by the owner' => [[ProjectResource::class => [...PROJECT_AUTHORITY, 'withhold' => ['members.pivot.role']]], []],
    ]);

    it('asks before it answers where the entry says to', function (): void {
        $project = project('Ours', ['Ada' => 'lead']);
        serveRelations([ProjectResource::class => ['view:members' => [...PROJECT_AUTHORITY, 'confirm' => true]]]);
        $agent = projectAgent();

        $asked = $this->callMcpTool('filament_list_project_related_members', ['id' => $project->id], $agent);

        expect($asked->structured)->toHaveKey('confirmation')
            ->and(json_encode($asked->structured))->not->toContain('Ada')
            ->and(array_column(relatedRows($this->confirmMcpTool('filament_list_project_related_members', ['id' => $project->id], $agent)), 'name'))->toBe(['Ada']);
    });
});

describe('expose = all', function (): void {
    beforeEach(function (): void {
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read']);
    });

    it('serves a list where a policy answers for both the owner and what it is related to', function (): void {
        Gate::policy(Order::class, OrderPolicy::class);

        expect($this->mcpTools()->names())->toContain('filament_list_orders')->not->toContain('filament_list_order_related_notes')
            ->and($this->mcpTools()->refusals['filament:'.OrderResource::class.':list:view:notes'][0]->message)->toContain('[viewAny] method of ['.OrderNote::class."]'s policy too");

        Gate::policy(OrderNote::class, OrderPolicy::class);
        $this->refreshMcpTools();
        $tool = $this->mcpTool('filament_list_order_related_notes');

        expect($tool->authority->scopes)->toBe(['panel:read'])
            ->and($tool->authority->abilities)->toBe(['viewAny,'.Order::class, 'viewAny,'.OrderNote::class])
            // More people may open the view page than may edit the record.
            ->and($tool->target->toArray()['page'])->toBe('view');
    });

    it('takes the resource\'s own answer with authority = resource, and only where something answers for what is related', function (): void {
        config()->set('mcp-bridge.sources.filament.authority', 'resource');
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(Project::class, OrderPolicy::class);

        // The notes manager answers for itself; the two of a project ask a
        // policy that Person and Task do not have, so Filament lets everyone in.
        expect($this->mcpTools()->names())->toContain('filament_list_order_related_notes', 'filament_list_projects')
            ->not->toContain('filament_list_project_related_members', 'filament_list_project_related_tasks')
            ->and($this->mcpTools()->refusals['filament:'.ProjectResource::class.':list:view:members'][0]->message)->toContain('it does not override canViewForRecord()');

        Gate::policy(Person::class, OrderPolicy::class);
        $this->refreshMcpTools();

        expect($this->mcpTools()->names())->toContain('filament_list_project_related_members');
    });

    it('refuses a relation manager that skips authorization, whatever its related resource would answer', function (): void {
        config()->set('mcp-bridge.sources.filament.authority', 'resource');
        foreach ([Project::class, Person::class] as $model) {
            Gate::policy($model, OrderPolicy::class);
        }
        MembersRelationManager::$linkedResource = PersonResource::class;

        expect($this->mcpTool('filament_list_project_related_members')->target->toArray()['page'])->toBe('view');

        MembersRelationManager::skipAuthorization();
        $this->refreshMcpTools();

        // The page that manages the same people asks their policy itself.
        expect($this->mcpTool('filament_list_project_related_members')->target->toArray()['page'])->toBe('people');
    });

    it('leaves out a list its entry excludes, and those of a resource, or to a resource, switched off', function (array $resources, array $relations): void {
        NotesRelationManager::$linkedResource = OrderNoteResource::class;
        ManageOrderNotes::$linkedResource = OrderNoteResource::class;
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(OrderNote::class, OrderPolicy::class);
        config()->set('mcp-bridge.sources.filament.resources', $resources);
        serveRelations($relations);

        $this->assertToolMissing('filament_list_order_related_notes');
    })->with([
        'the list' => [[], [OrderResource::class => ['view:notes' => ['exclude' => true]]]],
        'the resource' => [[OrderResource::class => ['exclude' => true]], []],
        'the related resource' => [[OrderNoteResource::class => ['exclude' => true]], []],
        'the relationship withheld' => [[OrderResource::class => ['withhold' => ['notes']]], []],
    ]);

    it('warns of a list nothing answers for, which nobody named', function (): void {
        Gate::policy(Order::class, OrderPolicy::class);

        $finding = collect(app(Linter::class)->lint(only: 'filament'))->firstWhere('subject', 'filament:'.OrderResource::class.':list:view:notes');

        expect($finding?->level)->toBe('warning');
    });
});

describe('declared on what shows the records', function (): void {
    beforeEach(function (): void {
        app(PanelRegistry::class)->register(
            Panel::make()->id('declared')->path('declared')->resources([DeclaredProjectResource::class]),
        );
        config()->set('mcp-bridge.sources.filament.panel', 'declared');
    });

    it('reads the attributes of the relation manager', function (): void {
        $tool = $this->mcpTool('filament_list_project_related_members');

        expect($tool->target->toArray()['page'])->toBe('view')
            ->and($tool->authority->scopes)->toBe(['projects:read'])
            ->and($tool->authority->abilities)->toBe(['see-projects'])
            ->and($tool->limits->rateLimit)->toBe('5/minute')
            ->and($tool->input->fields['sort']->enum)->toBe(['name', '-name']);
    });

    it('adds the entry that names the table to them', function (): void {
        serveRelations([DeclaredProjectResource::class => ['view:members' => ['scopes' => ['people:read'], 'rate_limit' => '9/minute']]]);

        $tool = collect($this->mcpTools()->definitions)->firstWhere('candidateId', 'filament:'.DeclaredProjectResource::class.':list:view:members');

        expect($tool->authority->scopes)->toEqualCanonicalizing(['projects:read', 'people:read'])
            ->and($tool->limits->rateLimit)->toBe('9/minute');
    });

    it('serves a manager on the page an entry names rather than on the view page', function (): void {
        serveRelations([DeclaredProjectResource::class => ['edit:members' => []]]);

        expect($this->mcpTool('filament_list_project_related_members')->target->toArray()['page'])->toBe('edit')
            ->and($this->mcpTools()->refusals)->toBe([]);
    });

    it('keeps off a list its manager ignores, whatever an entry says', function (): void {
        serveRelations([DeclaredProjectResource::class => ['view:tasks' => PROJECT_AUTHORITY]]);

        $this->assertToolMissing('filament_list_project_related_tasks');
    });

    it('serves an action from the page its whole entry names', function (): void {
        $project = project('Ours', ['Ada' => 'lead']);
        Task::query()->create(['title' => 'Paint', 'project_id' => $project->id]);

        $released = $this->confirmMcpTool('filament_dissociate_project_tasks', ['id' => $project->id, 'task_id' => 1], projectAgent(scopes: ['projects:write']));

        expect($this->mcpTool('filament_dissociate_project_tasks')->target->toArray()['page'])->toBe('view')
            ->and($released->isError)->toBeFalse()
            ->and(Task::query()->find(1)?->project_id)->toBeNull();
    });

    it('reports an attribute the list does not read', function (): void {
        $findings = array_filter(
            app(Linter::class)->lint(only: 'filament'),
            fn (Finding $finding): bool => $finding->code === 'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE' && str_contains($finding->subject, ':list:view:members'),
        );

        expect(array_values(array_map(fn (Finding $finding): string => $finding->message, $findings)))
            ->toBe(['#[McpParam] is not read on what shows related records, so it changes nothing here.']);
    });
});

describe('attaching and associating', function (): void {
    it('looks a person up by name, answers their key, and takes it', function (): void {
        $project = project('Ours', ['Ada' => 'lead']);
        project('Theirs', ['Adam' => 'lead', 'Cat' => 'lead']);
        serveRelatedActions([ProjectResource::class => ['edit:members:attach' => PROJECT_AUTHORITY]]);
        $agent = projectAgent();
        $call = fn (array $arguments): ToolResult => $this->callMcpTool('filament_attach_project_members', ['id' => $project->id, ...$arguments], $agent);

        $found = $call(['options_for' => 'recordId', 'search' => 'ad']);

        // Not Ada, who is on the project already.
        expect(json_encode($found->structured))->toContain('Adam')->not->toContain('Ada"')->not->toContain('Cat');

        $attached = $call(['recordId' => Person::query()->where('name', 'Adam')->sole()->id, 'role' => 'guest']);

        expect($attached->isError)->toBeFalse()
            ->and($project->members()->pluck('role', 'name')->all())->toBe(['Ada' => 'lead', 'Adam' => 'guest']);
    });

    it('looks up a task that belongs to nothing, associates it, and lets it go again', function (): void {
        $project = project('Ours');
        Task::query()->create(['title' => 'Paint']);
        Task::query()->create(['title' => 'Plaster']);
        serveRelatedActions([ProjectResource::class => array_fill_keys(['view:tasks:associate', 'view:tasks:dissociate'], PROJECT_AUTHORITY)]);
        $agent = projectAgent();

        $found = $this->callMcpTool('filament_associate_project_tasks', ['id' => $project->id, 'options_for' => 'recordId', 'search' => 'pai'], $agent);

        expect(json_encode($found->structured))->toContain('Paint')->not->toContain('Plaster');

        $associated = $this->callMcpTool('filament_associate_project_tasks', ['id' => $project->id, 'recordId' => 1], $agent);

        expect($associated->isError)->toBeFalse()
            ->and(Task::query()->find(1)?->project_id)->toBe($project->id);

        $released = $this->confirmMcpTool('filament_dissociate_project_tasks', ['id' => $project->id, 'task_id' => 1], $agent);

        expect($this->mcpTool('filament_dissociate_project_tasks')->description)->toContain('Removes the link, not the record.')->not->toContain('Deletes')
            ->and($released->isError)->toBeFalse()
            ->and(Task::query()->find(1)?->project_id)->toBeNull();
    });

    it('edits what is held on the link and detaches the person, and no one of another project', function (): void {
        $project = project('Ours', ['Ada' => 'lead']);
        project('Theirs', ['Ben' => 'lead']);
        serveRelatedActions([ProjectResource::class => array_fill_keys(['edit:members:edit', 'edit:members:detach'], PROJECT_AUTHORITY)]);
        $agent = projectAgent();

        $edited = $this->callMcpTool('filament_edit_project_members', ['id' => $project->id, 'member_id' => 1, 'name' => 'Ada L', 'role' => 'guest'], $agent);
        $other = $this->callMcpTool('filament_edit_project_members', ['id' => $project->id, 'member_id' => 2, 'name' => 'Benny', 'role' => 'guest'], $agent);

        expect($edited->isError)->toBeFalse()
            ->and($project->members()->pluck('role', 'name')->all())->toBe(['Ada L' => 'guest'])
            ->and($other->isError)->toBeTrue()
            ->and(Person::query()->find(2)?->name)->toBe('Ben');

        $this->confirmMcpTool('filament_detach_project_members', ['id' => $project->id, 'member_id' => 1], $agent);

        expect(DB::table('memberships')->pluck('person_id')->all())->toBe([2]);
    });

    it('runs a manager\'s actions only on a page that shows it, and with the properties it is given', function (): void {
        $project = project('Ours');
        $project->tasks()->createMany([['title' => 'Open', 'done' => false], ['title' => 'Closed', 'done' => true]]);
        Task::query()->create(['title' => 'Paint']);
        serveRelatedActions([ProjectResource::class => array_fill_keys(['edit:tasks:associate', 'view:tasks:dissociate'], PROJECT_AUTHORITY)]);
        $agent = projectAgent();

        // The edit page leaves the tasks out, though the resource registers them.
        $associated = $this->callMcpTool('filament_associate_project_tasks', ['id' => $project->id, 'recordId' => 3], $agent);
        // The manager is told to show open tasks alone, so a closed one is not here.
        $closed = $this->confirmMcpTool('filament_dissociate_project_tasks', ['id' => $project->id, 'task_id' => 2], $agent);

        expect($associated->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN')
            ->and($closed->isError)->toBeTrue()
            ->and(Task::query()->pluck('project_id', 'title')->all())->toBe(['Open' => $project->id, 'Closed' => $project->id, 'Paint' => null]);
    });

    it('offers no search that would tell a withheld title, nor names one when it refuses', function (array $relations, array $resources, array $everywhere = [], ?string $related = null, array $hidden = []): void {
        MembersRelationManager::$linkedResource = $related;
        Person::$hides = $hidden;
        config()->set('mcp-bridge.security.withhold', $everywhere);
        $project = project('Ours');
        project('Theirs', ['Ada' => 'lead']);
        config()->set('mcp-bridge.sources.filament.resources', $resources);
        config()->set('mcp-bridge.sources.filament.relations', $relations);
        serveRelatedActions([ProjectResource::class => ['edit:members:attach' => PROJECT_AUTHORITY]]);

        $tool = $this->mcpTool('filament_attach_project_members');
        $refused = $this->callMcpTool('filament_attach_project_members', ['id' => $project->id, 'recordId' => 99, 'role' => 'guest'], projectAgent());

        expect($tool->input->fields)->not->toHaveKey('search')
            ->and($tool->input->fields['options_for']->enum ?? [])->not->toContain('recordId')
            ->and($refused->isError)->toBeTrue()
            ->and(json_encode($refused->structured))->not->toContain('Ada');
    })->with([
        'by the table\'s entry, on another page' => [[ProjectResource::class => ['view:members' => [...PROJECT_AUTHORITY, 'withhold' => ['name']]]], []],
        'by the owner, through the relationship' => [[], [ProjectResource::class => [...PROJECT_AUTHORITY, 'withhold' => ['members.name']]]],
        'by the related resource' => [[], [PersonResource::class => [...PROJECT_AUTHORITY, 'withhold' => ['name']]], [], PersonResource::class],
        'everywhere' => [[], [], ['name']],
        'by the model' => [[], [], [], null, ['name']],
    ]);

    it('leaves a form its own field named search', function (): void {
        $project = project('Ours');
        project('Theirs', ['Ada' => 'lead']);
        serveRelatedActions([ProjectResource::class => ['edit:members:seat' => PROJECT_AUTHORITY]]);
        $input = $this->mcpTool('filament_seat_project_members')->input->fields;

        expect($input['search']->origin)->not->toContain('filament:search')
            ->and($input['options_for']->enum ?? [])->not->toContain('recordId');
    });

    it('answers everyone a preloaded dropdown opens with, and those a search leaves', function (): void {
        $project = project('Ours');
        project('Theirs', ['Ada' => 'lead', 'Ben' => 'lead']);
        serveRelatedActions([ProjectResource::class => ['people:table:invite' => PROJECT_AUTHORITY]]);
        $agent = projectAgent();
        $labels = fn (array $arguments): array => array_column($this->callMcpTool('filament_invite_project_members', ['id' => $project->id, 'options_for' => 'recordId', ...$arguments], $agent)->structured['data']['options'], 'label');

        expect($labels([]))->toBe(['Ada', 'Ben'])
            ->and($labels(['search' => 'be']))->toBe(['Ben']);
    });

    it('attaches several people at once where the dropdown takes several', function (): void {
        $project = project('Ours');
        project('Theirs', ['Ada' => 'lead', 'Ben' => 'lead', 'Cat' => 'lead']);
        serveRelatedActions([ProjectResource::class => ['people:table:gather' => PROJECT_AUTHORITY]]);

        $result = $this->callMcpTool('filament_gather_project_members', ['id' => $project->id, 'recordId' => ['1', '3']], projectAgent());

        expect($result->isError)->toBeFalse()
            ->and($project->members()->pluck('name')->all())->toBe(['Ada', 'Cat']);
    });
});
