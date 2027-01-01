<?php

declare(strict_types=1);

use Filament\Panel;
use Filament\PanelRegistry;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderPolicy;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Project;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Task;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskComment;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskCommentResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource;

const NESTED_AUTHORITY = ['scopes' => ['tasks'], 'abilities' => ['use-tasks']];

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
    Schema::create('projects', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->boolean('hidden')->default(false);
        $table->timestamps();
    });
    Schema::create('tasks', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('project_id')->nullable();
        $table->string('title');
        $table->boolean('done')->default(false);
        $table->timestamps();
    });
    Schema::create('task_comments', function (Blueprint $table): void {
        $table->id();
        $table->foreignId('task_id');
        $table->string('body');
        $table->timestamps();
    });

    createTokensTable();
    createAuditTable();

    config()->set('auth.providers.users.model', PanelUser::class);
    config()->set('mcp-bridge.sources.filament.enabled', true);
    config()->set('mcp-bridge.sources.filament.panel', 'works');
    config()->set('mcp-bridge.sources.filament.resources', [TaskResource::class => NESTED_AUTHORITY, TaskCommentResource::class => NESTED_AUTHORITY]);
    config()->set('mcp-bridge.sources.filament.relations', [TaskResource::class => ['view:comments' => NESTED_AUTHORITY]]);
    config()->set('mcp-bridge.sources.filament.actions', [TaskResource::class => array_fill_keys(
        ['create:create', 'edit:save', 'index:quick', 'table:finish', 'edit:comments:delete', 'edit:comments:reword'],
        NESTED_AUTHORITY,
    )]);
    Gate::define('use-tasks', fn (Authenticatable $user): bool => true);

    app(PanelRegistry::class)->register(
        Panel::make()->id('works')->path('works')->resources([ProjectResource::class, TaskResource::class, TaskCommentResource::class]),
    );

    // The panel's own routes, which its pages make their links from.
    require dirname(__DIR__, 2).'/vendor/filament/filament/routes/web.php';
    app('router')->getRoutes()->refreshNameLookups();

    DB::table('projects')->insert([['id' => 1, 'name' => 'Bridge', 'hidden' => false], ['id' => 2, 'name' => 'Tunnel', 'hidden' => false], ['id' => 3, 'name' => 'Vault', 'hidden' => true]]);
    DB::table('tasks')->insert([
        ['id' => 11, 'project_id' => 1, 'title' => 'Survey'],
        ['id' => 12, 'project_id' => 1, 'title' => 'Dig'],
        ['id' => 21, 'project_id' => 2, 'title' => 'Vent'],
        ['id' => 31, 'project_id' => 3, 'title' => 'Locks'],
        ['id' => 41, 'project_id' => null, 'title' => 'Loose'],
    ]);
    DB::table('task_comments')->insert([['id' => 111, 'task_id' => 11, 'body' => 'Wet ground.'], ['id' => 211, 'task_id' => 21, 'body' => 'Fan broke.']]);

    $user = PanelUser::query()->create(['name' => 'Agent', 'email' => 'agent@example.com', 'password' => 'x', 'panel_access' => true]);
    $this->agent = $user->withMcpToken($user->createMcpToken('agent', ['tasks'])->accessToken);
});

it('takes the key of every parent, from the outermost in', function (): void {
    $required = fn (string $tool): array => array_keys(array_filter($this->mcpTool($tool)->input->fields, fn (Field $field): bool => $field->required));

    expect($required('filament_list_tasks'))->toBe(['project_id'])
        ->and($required('filament_get_task'))->toBe(['project_id', 'id'])
        ->and($required('filament_create_task'))->toBe(['project_id', 'title'])
        ->and($required('filament_quick_task'))->toBe(['project_id', 'title'])
        ->and($required('filament_save_task'))->toBe(['project_id', 'id'])
        ->and($required('filament_finish_task'))->toBe(['project_id', 'id'])
        ->and($required('filament_list_task_related_comments'))->toBe(['project_id', 'id'])
        ->and($required('filament_delete_task_comments'))->toBe(['project_id', 'id', 'comment_id'])
        ->and($required('filament_list_task_comments'))->toBe(['project_id', 'task_id'])
        ->and($required('filament_reword_task_comments'))->toBe(['project_id', 'id', 'comment_id', 'body'])
        // The forms show these keys and let nobody change them.
        ->and($this->mcpTool('filament_save_task')->input->get('project_id')?->origin)->toBe(['filament:parent'])
        ->and($this->mcpTool('filament_save_task')->input->get('id')?->origin)->toBe(['filament:key'])
        ->and($this->mcpTool('filament_list_task_comments')->input->get('project_id')?->description)->toBe('Which project the task belongs to.')
        ->and($this->mcpTool('filament_list_tasks')->description)->toContain("List one project's tasks");
});

it('lists the records of the parent named, never another\'s nor all of them', function (): void {
    $titles = fn (array $arguments): array => array_column($this->callMcpTool('filament_list_tasks', $arguments, $this->agent)->structured['data'] ?? [], 'title');

    expect($titles(['project_id' => 1]))->toBe(['Survey', 'Dig'])
        ->and($titles(['project_id' => 2, 'sort' => '-title']))->toBe(['Vent'])
        // None, one the parent's own resource does not show, and one that is not there.
        ->and($this->callMcpTool('filament_list_tasks', [], $this->agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        ->and($this->callMcpTool('filament_list_tasks', ['project_id' => 3], $this->agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        ->and($this->callMcpTool('filament_list_tasks', ['project_id' => 9], $this->agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        ->and(array_column($this->callMcpTool('filament_list_task_comments', ['project_id' => 1, 'task_id' => 11], $this->agent)->structured['data'] ?? [], 'body'))->toBe(['Wet ground.'])
        ->and($this->callMcpTool('filament_list_task_comments', ['project_id' => 2, 'task_id' => 11], $this->agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND');
});

it('takes the parent from the call alone, whatever the request\'s own route carries', function (): void {
    $request = Request::create('/2/mcp');
    $request->setRouteResolver(function () use ($request): Route {
        $route = (new Route('GET', '{project}/mcp', fn (): null => null))->bind($request);
        $route->setParameter('project', 2);

        return $route;
    });
    app()->instance('request', $request);

    expect(array_column($this->callMcpTool('filament_list_tasks', ['project_id' => 1], $this->agent)->structured['data'] ?? [], 'title'))->toBe(['Survey', 'Dig'])
        ->and(Filament\Support\original_request())->toBe($request);
});

it('reads a record under its own parent only', function (): void {
    $get = fn (int $project, int $id): mixed => $this->callMcpTool('filament_get_task', ['project_id' => $project, 'id' => $id], $this->agent);

    expect($get(1, 11)->structured['data'] ?? null)->toBe(['id' => 11, 'title' => 'Survey', 'project.name' => 'Bridge'])
        ->and($get(2, 11)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        ->and($this->callMcpTool('filament_get_task_comment', ['project_id' => 1, 'task_id' => 11, 'id' => 111], $this->agent)->structured['data'] ?? null)->toBe(['id' => 111, 'body' => 'Wet ground.'])
        ->and($this->callMcpTool('filament_get_task_comment', ['project_id' => 1, 'task_id' => 11, 'id' => 211], $this->agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        ->and(array_column($this->callMcpTool('filament_list_task_related_comments', ['project_id' => 1, 'id' => 11], $this->agent)->structured['data'] ?? [], 'id'))->toBe([111])
        ->and($this->callMcpTool('filament_list_task_related_comments', ['project_id' => 2, 'id' => 11], $this->agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND');
});

it('names no record of another parent in a confirmation', function (): void {
    config()->set('mcp-bridge.sources.filament.resources', [TaskResource::class => [...NESTED_AUTHORITY, 'confirm' => true, 'preview' => ['title']]]);
    $this->refreshMcpTools();

    expect($this->callMcpTool('filament_get_task', ['project_id' => 1, 'id' => 11], $this->agent)->structured['confirmation']['subject'] ?? null)->toBe(['title' => 'Survey'])
        ->and($this->callMcpTool('filament_get_task', ['project_id' => 2, 'id' => 11], $this->agent)->text)->not->toContain('Survey');
});

it('makes a record in the parent named, and links to it there', function (string $tool): void {
    $result = $this->callMcpTool($tool, ['project_id' => 2, 'title' => 'Light'], $this->agent);

    expect($result->isError)->toBeFalse($result->text)
        ->and(Task::query()->where('title', 'Light')->sole()->project_id)->toBe(2)
        ->and($this->callMcpTool($tool, ['project_id' => 3, 'title' => 'Dark'], $this->agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND')
        ->and(Task::query()->where('title', 'Dark')->exists())->toBeFalse();

    if ($tool === 'filament_create_task') {
        expect($result->structured['data']['redirect'] ?? null)->toEndWith('/works/projects/2/tasks/'.$result->structured['data']['record']);
    }
})->with(['filament_create_task', 'filament_quick_task']);

it('changes a record under its own parent only', function (): void {
    $calls = [
        'filament_save_task' => ['id' => 11, 'title' => 'Resurvey'],
        'filament_finish_task' => ['id' => 11],
        'filament_delete_task_comments' => ['id' => 11, 'comment_id' => 111],
    ];

    foreach ($calls as $tool => $arguments) {
        expect($this->confirmMcpTool($tool, ['project_id' => 2, ...$arguments], $this->agent)->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND');
    }

    expect(Task::query()->find(11))->title->toBe('Survey')->done->toBeFalse()
        ->and(TaskComment::query()->count())->toBe(2);

    foreach ($calls as $tool => $arguments) {
        $result = $this->confirmMcpTool($tool, ['project_id' => 1, ...$arguments], $this->agent);
        expect($result->isError)->toBeFalse($result->text);
    }

    expect(Task::query()->find(11))->title->toBe('Resurvey')->done->toBeTrue()
        ->and(TaskComment::query()->pluck('id')->all())->toBe([211]);
});

it('refuses a person the parent\'s resource keeps out', function (): void {
    Gate::policy(Project::class, (new class
    {
        public function viewAny(): bool
        {
            return false;
        }
    })::class);

    foreach (['filament_list_tasks' => [], 'filament_get_task' => ['id' => 11], 'filament_create_task' => ['title' => 'Light']] as $tool => $arguments) {
        expect($this->callMcpTool($tool, ['project_id' => 1, ...$arguments], $this->agent)->errorCode)->toBe('MCP_BRIDGE_FORBIDDEN');
    }
});

it('asks for an answer from every parent too under expose = all', function (string $authority, array $abilities): void {
    config()->set('mcp-bridge.sources.filament.resources', []);
    config()->set('mcp-bridge.sources.filament.relations', []);
    config()->set('mcp-bridge.sources.filament.actions', []);
    config()->set('mcp-bridge.sources.filament.expose', 'all');
    config()->set('mcp-bridge.sources.filament.authority', $authority);
    config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'tasks', 'write' => 'tasks']);
    Gate::policy(Task::class, OrderPolicy::class);

    $refused = app(ManifestCompiler::class)->compile()->refusals;

    foreach (['list', 'get', 'create:create', 'list:view:comments'] as $tool) {
        expect($refused['filament:'.TaskResource::class.":{$tool}"][0]->message ?? null)->toContain('Project');
    }

    Gate::policy(Project::class, OrderPolicy::class);
    $this->refreshMcpTools();

    expect($this->mcpTool('filament_list_tasks')->authority->abilities)->toBe($abilities)
        ->and($this->mcpTool('filament_create_task')->authority->abilities[1])->toBe($abilities[1]);
})->with([
    'the policies' => ['policy', ['viewAny,'.Task::class, 'viewAny,'.Project::class]],
    'the resources' => ['resource', [FilamentExecutor::ACCESS.','.TaskResource::class, FilamentExecutor::ACCESS.','.ProjectResource::class]],
]);
