<?php

declare(strict_types=1);

use Filament\Panel;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Filament\Pages\ManageMcpTokens;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;
use Livewire\Livewire;

$installed = class_exists(Panel::class);

function person(int $id): AgentUser
{
    return AgentUser::query()->create([
        'id' => $id,
        'name' => "Person {$id}",
        'email' => "person{$id}@example.com",
        'password' => 'x',
    ]);
}

beforeEach(function (): void {
    Schema::create('users', function ($table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    createTokensTable();
    defineCommands();

    config()->set('auth.providers.users.model', AgentUser::class);
    Gate::define('manageMcpTokens', fn (AgentUser $user): bool => $user->id === 1);
});

it('is refused to anyone the manageMcpTokens gate does not allow', function (): void {
    Livewire::actingAs(person(2))->test(ManageMcpTokens::class)->assertForbidden();
})->skip(! $installed, 'filament/filament is not installed');

it('lists every token with its owner, and revokes any of them', function (): void {
    $admin = person(1);
    $theirs = person(2)->createMcpToken('n8n', ['ops:read'])->accessToken;

    Livewire::actingAs($admin)
        ->test(ManageMcpTokens::class)
        ->assertCanSeeTableRecords([$theirs])
        ->assertSee('person2@example.com')
        ->callTableAction('revoke', $theirs);

    expect($theirs->fresh()?->isUsable())->toBeFalse();
})->skip(! $installed, 'filament/filament is not installed');

it('issues a token for another user at a level, and shows it once', function (string $level, array $scopes): void {
    $admin = person(1);
    person(2);

    Livewire::actingAs($admin)
        ->test(ManageMcpTokens::class)
        ->callAction('issue', data: ['user' => 'person2@example.com', 'name' => 'Claude', 'level' => $level])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $token = McpToken::query()->sole();

    expect($token->tokenable_id)->toBe(2)
        ->and($token->scopes)->toBe($scopes);
})->with([
    'view' => ['view', ['ops:read']],
    'view and change' => ['change', ['ops:read', 'ops:write']],
])->skip(! $installed, 'filament/filament is not installed');

it('shows a tenant administrator only that tenant\'s tokens, and binds what they issue to it', function (): void {
    $admin = person(1);
    $other = person(2);
    app()->bind(ResolvesTenant::class, TenantResolver::class);

    $ours = McpToken::issue($other, 'ours', ['ops:read'], binding: 'a');
    $theirs = McpToken::issue($other, 'theirs', ['ops:read'], binding: 'b');
    TenantResolver::$answer = 'a';

    Livewire::actingAs($admin)
        ->test(ManageMcpTokens::class)
        ->assertCanSeeTableRecords([$ours->accessToken])
        ->assertCanNotSeeTableRecords([$theirs->accessToken])
        ->callAction('issue', data: ['user' => 'person2@example.com', 'name' => 'Claude', 'level' => 'view', 'binding' => 'b'])
        ->assertHasNoActionErrors();

    expect(McpToken::query()->latest('id')->first()?->binding)->toBe('a');
})->skip(! $installed, 'filament/filament is not installed');

it('refuses a user who does not exist', function (): void {
    Livewire::actingAs(person(1))
        ->test(ManageMcpTokens::class)
        ->callAction('issue', data: ['user' => 'nobody@example.com', 'name' => 'Claude', 'level' => 'view'])
        ->assertHasActionErrors(['user']);

    expect(McpToken::query()->count())->toBe(0);
})->skip(! $installed, 'filament/filament is not installed');

it('leaves out of the view level a scope a change tool also asks for', function (): void {
    // A read tool that shares its scope with a change tool: granting that
    // scope for reading would open the change tool too.
    $read = toolNamed('get_stats', compileCommandFixtures())->toArray();
    $read['authority']['scopes'] = ['ops:read', 'ops:write'];

    $manifest = Mockery::mock(ManifestRepository::class)->makePartial();
    $manifest->shouldReceive('all')->andReturn([
        'get_stats' => ToolDefinition::fromArray($read),
        'recalculate_stats' => toolNamed('recalculate_stats', compileCommandFixtures()),
    ]);

    expect($manifest->scopes(readOnly: true))->toBe(['ops:read'])
        ->and($manifest->scopes())->toBe(['ops:read', 'ops:write']);
});
