<?php

declare(strict_types=1);

use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Enums\Outcome;
use KayedSpace\McpBridge\Filament\Pages\McpActivity;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\ArchivedAgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;
use KayedSpace\McpBridge\Tests\Fixtures\UuidAgentUser;
use Livewire\Livewire;

function actorOf(string $type, string $id, string $tool, Outcome $outcome = Outcome::Allowed): McpAuditEntry
{
    return McpAuditEntry::query()->forceCreate([
        'tool' => $tool, 'source' => 'route', 'server' => 'default', 'actor_type' => $type, 'actor_id' => $id,
        'client' => 'Claude', 'request_id' => $tool, 'arguments' => [], 'outcome' => $outcome->value,
        'error_code' => $outcome === Outcome::Refused ? 'MCP_BRIDGE_SCOPE_DENIED' : null, 'duration_ms' => 1, 'created_at' => now(),
    ]);
}

function agent(int $id): AgentUser
{
    return AgentUser::query()->create(['id' => $id, 'name' => "Person {$id}", 'email' => "person{$id}@example.com", 'password' => 'x']);
}

beforeEach(function (): void {
    if (! class_exists(Panel::class)) {
        $this->markTestSkipped('filament/filament is not installed');
    }

    Schema::create('users', function ($table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    config()->set('auth.providers.users.model', AgentUser::class);
    Gate::define('manageMcpTokens', fn (Model $user): bool => in_array($user->getAttribute('email'), ['person1@example.com', 'admin@example.com'], true));
});

afterEach(fn () => AgentUser::clearBootedModels());

it('is refused to anyone the manageMcpTokens gate does not allow', function (): void {
    createAuditTable();

    Livewire::actingAs(agent(2))->test(McpActivity::class)->assertForbidden();
});

it('lists the calls of everyone the owner query returns, and only theirs', function (): void {
    createAuditTable();
    $admin = agent(1);
    agent(2);
    agent(3);
    $shown = actorOf(AgentUser::class, '2', 'list_orders');
    $refused = actorOf(AgentUser::class, '2', 'delete_order', Outcome::Refused);
    $otherTenant = actorOf(AgentUser::class, '3', 'list_invoices');
    $otherModel = actorOf(TestUser::class, '2', 'list_reports');
    AgentUser::addGlobalScope('tenant', fn (Builder $query) => $query->where('id', '!=', 3));

    Livewire::actingAs($admin)
        ->test(McpActivity::class)
        ->assertCanSeeTableRecords([$shown, $refused])
        ->assertCanNotSeeTableRecords([$otherTenant, $otherModel])
        ->assertSee('person2@example.com')
        ->assertSee('MCP_BRIDGE_SCOPE_DENIED')
        ->filterTable('outcome', Outcome::Refused->value)
        ->assertCanSeeTableRecords([$refused])
        ->assertCanNotSeeTableRecords([$shown]);
});

it('narrows the calls to one person, found among the people the owner query returns', function (): void {
    createAuditTable();
    $admin = agent(1);
    agent(2);
    agent(3);
    agent(4);
    $hers = actorOf(AgentUser::class, '2', 'list_orders');
    $theirs = actorOf(AgentUser::class, '4', 'list_orders');
    AgentUser::addGlobalScope('tenant', fn (Builder $query) => $query->where('id', '!=', 3));

    $page = Livewire::actingAs($admin)->test(McpActivity::class);
    $filter = $page->instance()->getTable()->getFilter('actor_id');

    expect($filter?->getSearchResultsUsingCallback()?->__invoke('person'))->toBe(['1' => 'person1@example.com', '2' => 'person2@example.com', '4' => 'person4@example.com']);

    $page->filterTable('actor_id', '2')
        ->assertCanSeeTableRecords([$hers])
        ->assertCanNotSeeTableRecords([$theirs]);
});

it('keeps what the agents of a deleted person did, and never another tenant\'s', function (): void {
    createAuditTable();
    Schema::table('users', fn ($table) => $table->softDeletes());
    config()->set('auth.providers.users.model', ArchivedAgentUser::class);
    $person = fn (int $id): ArchivedAgentUser => ArchivedAgentUser::query()->create(['id' => $id, 'name' => "Person {$id}", 'email' => "person{$id}@example.com", 'password' => 'x']);
    [$admin, $left, $elsewhere] = [$person(1), $person(2), $person(3)];
    $theirs = actorOf(ArchivedAgentUser::class, '2', 'delete_order');
    $otherTenant = actorOf(ArchivedAgentUser::class, '3', 'delete_invoice');
    $left->delete();
    $elsewhere->delete();
    ArchivedAgentUser::addGlobalScope('tenant', fn (Builder $query) => $query->where('id', '!=', 3));

    $page = Livewire::actingAs($admin)
        ->test(McpActivity::class)
        ->assertCanSeeTableRecords([$theirs])
        ->assertCanNotSeeTableRecords([$otherTenant])
        ->assertSee('person2@example.com');

    // Found by the filter as well, which searches the people the page shows.
    expect($page->instance()->getTable()->getFilter('actor_id')?->getSearchResultsUsingCallback()?->__invoke('person'))
        ->toBe(['1' => 'person1@example.com', '2' => 'person2@example.com']);
});

it('matches people keyed by uuid against the string the trail holds', function (): void {
    createAuditTable();
    Schema::create('uuid_users', function ($table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->timestamps();
    });
    config()->set('auth.providers.users.model', UuidAgentUser::class);
    $admin = UuidAgentUser::query()->create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => 'x']);
    $huda = UuidAgentUser::query()->create(['name' => 'Huda', 'email' => 'huda@example.com', 'password' => 'x']);
    $hers = actorOf(UuidAgentUser::class, $huda->id, 'list_orders');

    Livewire::actingAs($admin)
        ->test(McpActivity::class)
        ->assertCanSeeTableRecords([$hers])
        ->assertSee('huda@example.com');
});

it('reads the owners first when the trail is on another connection', function (): void {
    config()->set('database.connections.trail', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
    config()->set('mcp-bridge.database.connection', 'trail');
    createAuditTable();
    $admin = agent(1);
    agent(2);
    $shown = actorOf(AgentUser::class, '2', 'list_orders');
    $stranger = actorOf(AgentUser::class, '9', 'list_orders');

    Livewire::actingAs($admin)
        ->test(McpActivity::class)
        ->assertCanSeeTableRecords([$shown])
        ->assertCanNotSeeTableRecords([$stranger]);
});
