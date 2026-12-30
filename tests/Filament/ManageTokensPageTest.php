<?php

declare(strict_types=1);

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Contracts\GrantsMcpScopes;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Filament\McpBridgePlugin;
use KayedSpace\McpBridge\Filament\Pages\ManageMcpTokens;
use KayedSpace\McpBridge\Filament\Pages\McpTokens;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TeamTokens;
use KayedSpace\McpBridge\Tests\Fixtures\StringKeyUser;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;
use KayedSpace\McpBridge\Tests\Fixtures\UuidAgentUser;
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
        ->callAction('issue', data: ['user' => 2, 'name' => 'Claude', 'level' => $level])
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
        ->callAction('issue', data: ['user' => 2, 'name' => 'Claude', 'level' => 'view', 'binding' => 'b'])
        ->assertHasNoActionErrors();

    expect(McpToken::query()->latest('id')->first()?->binding)->toBe('a');
})->skip(! $installed, 'filament/filament is not installed');

it('refuses a user who does not exist', function (): void {
    Livewire::actingAs(person(1))
        ->test(ManageMcpTokens::class)
        ->callAction('issue', data: ['user' => 999, 'name' => 'Claude', 'level' => 'view'])
        ->assertHasActionErrors(['user']);

    expect(McpToken::query()->count())->toBe(0);
})->skip(! $installed, 'filament/filament is not installed');

describe('on an application whose users are scoped', function (): void {
    afterEach(fn () => AgentUser::clearBootedModels());

    it('lists only tokens whose owner the owner model\'s own query shows, and cannot revoke the others', function (): void {
        $admin = person(1);
        $shown = person(2)->createMcpToken('shown', ['ops:read'])->accessToken;
        $hidden = person(3)->createMcpToken('hidden', ['ops:read'])->accessToken;
        AgentUser::addGlobalScope('tenant', fn (Builder $query) => $query->where('id', '!=', 3));

        $page = Livewire::actingAs($admin)
            ->test(ManageMcpTokens::class)
            ->assertCanSeeTableRecords([$shown])
            ->assertCanNotSeeTableRecords([$hidden]);

        try {
            $page->callTableAction('revoke', $hidden);
        } catch (Throwable) {
            // Filament may refuse a record its table cannot find; either way it stays.
        }

        expect($hidden->fresh()?->isUsable())->toBeTrue();
    });

    it('offers only the people the owner query shows and the page may issue for, comparing a key only with text that could be one', function (): void {
        $admin = person(1);
        person(2);
        person(3);
        person(4);
        AgentUser::addGlobalScope('tenant', fn (Builder $query) => $query->where('id', '!=', 3));

        // A subclass's own title wins over the package's translated one.
        $page = Livewire::actingAs($admin)->test(TeamTokens::class)->assertSee('Team tokens');
        $search = fn (string $text): array => (fn (): array => $this->search($text))->call($page->instance());

        expect(array_keys($search('person')))->toBe([1, 2])
            ->and(array_keys($search('2')))->toBe([2])
            ->and($search('Person 3'))->toBe([])
            ->and($search('person4'))->toBe([]);

        $page->callAction('issue', data: ['user' => 4, 'name' => 'Claude', 'level' => 'view'])
            ->assertHasActionErrors(['user']);

        expect(McpToken::query()->count())->toBe(0);
    });
})->skip(! $installed, 'filament/filament is not installed');

it('searches people keyed by uuid without comparing a word with the key', function (): void {
    Schema::create('uuid_users', function ($table): void {
        $table->uuid('id')->primary();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->timestamps();
    });
    $huda = UuidAgentUser::query()->create(['name' => 'Huda', 'email' => 'huda@example.com', 'password' => 'x']);
    $admin = person(1);
    config()->set('auth.providers.users.model', UuidAgentUser::class);

    $page = Livewire::actingAs($admin)->test(ManageMcpTokens::class)->instance();
    $search = fn (string $text): array => (fn (): array => $this->search($text))->call($page);

    expect($search('huda'))->toBe([$huda->id => 'huda@example.com'])
        ->and($search($huda->id))->toBe([$huda->id => 'huda@example.com'])
        ->and($search('42'))->toBe([]);
})->skip(! $installed, 'filament/filament is not installed');

it('finds people by a string key of any form its column takes, and by no other', function (string $column, string $key, string $other): void {
    Schema::create('string_key_users', function (Blueprint $table) use ($column): void {
        $table->{$column}('id')->primary();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->timestamps();
    });
    StringKeyUser::query()->create(['id' => $key, 'name' => 'Huda', 'email' => 'huda@example.com', 'password' => 'x']);
    $admin = person(1);
    config()->set('auth.providers.users.model', StringKeyUser::class);

    $page = Livewire::actingAs($admin)->test(ManageMcpTokens::class)->instance();
    $search = fn (string $text): array => (fn (): array => $this->search($text))->call($page);
    $owner = fn (string $key): mixed => (fn (): mixed => $this->ownerKeyed($key, $this->owners()))->call($page)?->getKey();

    // PostgreSQL ends the query with an error where the text is not of the column's type.
    expect(array_map(strval(...), array_keys($search($key))))->toBe([$key])
        ->and((string) $owner($key))->toBe($key)
        ->and($search($other))->toBe([])
        ->and($owner($other))->toBeNull()
        ->and(array_values($search('huda')))->toBe(['huda@example.com']);
})->with([
    'text' => ['string', 'staff-7', 'staff-8'],
    'a uuid' => ['uuid', '0199d2f0-6f3c-7c1e-8a52-2f3f0c7b9d10', 'staff-7'],
    'a number kept as text, too long for a script' => ['unsignedBigInteger', '7203685477580712345', 'staff-7'],
])->skip(! $installed, 'filament/filament is not installed');

it('narrows a level to the scopes the person holds, and refuses a level they hold none of', function (): void {
    app()->instance(GrantsMcpScopes::class, new class implements GrantsMcpScopes
    {
        public function for(Authenticatable $user, string $server): ?array
        {
            return $user->getAuthIdentifier() === 2 ? ['ops:read'] : [];
        }
    });
    $admin = person(1);
    person(2);
    person(3);

    Livewire::actingAs($admin)
        ->test(ManageMcpTokens::class)
        ->callAction('issue', data: ['user' => 2, 'name' => 'Claude', 'level' => 'change'])
        ->assertHasNoActionErrors()
        ->callAction('issue', data: ['user' => 3, 'name' => 'Claude', 'level' => 'view'])
        ->assertHasActionErrors(['level']);

    expect(McpToken::query()->sole()->scopes)->toBe(['ops:read']);
})->skip(! $installed, 'filament/filament is not installed');

it('registers only the pages the plugin is given', function (): void {
    $panel = Panel::make()->id('chosen');

    McpBridgePlugin::make()->pages([McpTokens::class])->register($panel);

    expect($panel->getPages())->toBe([McpTokens::class]);
})->skip(! $installed, 'filament/filament is not installed');

it('has no way to issue a token for someone else once the plugin says so, on a page of the application\'s own as well', function (string $page): void {
    $admin = person(1);
    $theirs = person(2)->createMcpToken('n8n', ['ops:read'])->accessToken;
    Filament::getDefaultPanel()->plugin(McpBridgePlugin::make()->issueForOthers(false));

    $page = Livewire::actingAs($admin)->test($page)->assertActionDoesNotExist('issue');

    // Named by a request anyway, it is still not there to run.
    $page->call('mountAction', 'issue')->assertActionNotMounted();

    // Seeing them and taking them back is what the page is for.
    $page->assertCanSeeTableRecords([$theirs])->callTableAction('revoke', $theirs);

    expect($theirs->fresh()?->isUsable())->toBeFalse();
})->with(['ManageMcpTokens' => [ManageMcpTokens::class], 'a subclass' => [TeamTokens::class]])->skip(! $installed, 'filament/filament is not installed');

it('still issues a person their own token when it issues none for others', function (): void {
    Gate::define('viewMcpBridge', fn (): bool => true);
    Filament::getDefaultPanel()->plugin(McpBridgePlugin::make()->issueForOthers(false));

    Livewire::actingAs(person(2))->test(McpTokens::class)->callAction('issue', data: ['name' => 'Claude', 'scopes' => ['ops:read']]);

    expect(McpToken::query()->sole()->tokenable_id)->toBe(2);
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
