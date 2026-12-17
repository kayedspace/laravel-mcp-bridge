<?php

declare(strict_types=1);

use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\NotificationMailbox;
use Filament\Panel;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Filament\Pages\McpTokens;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use Livewire\Livewire;

$installed = class_exists(Panel::class);

function tokenOwner(int $id): AgentUser
{
    return AgentUser::query()->create([
        'id' => $id,
        'name' => "Owner {$id}",
        'email' => "owner{$id}@example.com",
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

    config()->set('auth.providers.users.model', AgentUser::class);
    Gate::define('viewMcpBridge', fn (AgentUser $user): bool => true);
});

it('is closed outside local to a user the viewMcpBridge gate does not allow', function (): void {
    Gate::define('viewMcpBridge', fn (AgentUser $user): bool => $user->id === 1);

    Livewire::actingAs(tokenOwner(2))->test(McpTokens::class)->assertForbidden();
    Livewire::actingAs(tokenOwner(1))->test(McpTokens::class)->assertOk();
})->skip(! $installed, 'filament/filament is not installed');

it('issues a token that holds nothing unless scopes are picked', function (): void {
    Livewire::actingAs(tokenOwner(1))
        ->test(McpTokens::class)
        ->callAction('issue', data: ['name' => 'Claude'])
        ->assertHasNoActionErrors();

    expect(McpToken::query()->first()?->scopes)->toBe([]);
})->skip(! $installed, 'filament/filament is not installed');

it('requires an expiry no later than tokens.max_lifetime', function (): void {
    config()->set('mcp-bridge.tokens.max_lifetime', '30d');

    $owner = tokenOwner(1);

    Livewire::actingAs($owner)
        ->test(McpTokens::class)
        ->callAction('issue', data: ['name' => 'Claude', 'expires_at' => null])
        ->assertHasActionErrors(['expires_at' => 'required']);

    Livewire::actingAs($owner)
        ->test(McpTokens::class)
        ->callAction('issue', data: ['name' => 'Claude', 'expires_at' => Date::now()->addDays(60)->toDateTimeString()])
        ->assertHasActionErrors(['expires_at']);

    expect(McpToken::query()->count())->toBe(0);
})->skip(! $installed, 'filament/filament is not installed');

it('issues a token for the signed-in user and shows the plain text once', function (): void {
    $owner = tokenOwner(1);

    Livewire::actingAs($owner)
        ->test(McpTokens::class)
        ->callAction('issue', data: [
            'name' => 'Claude',
            'scopes' => ['courses:read'],
            'client' => 'claude-code',
            'expires_at' => Date::now()->addDays(30)->toDateTimeString(),
        ])
        ->assertHasNoActionErrors();

    $token = McpToken::query()->first();

    // Read as assertNotified() reads them.
    app(NotificationMailbox::class)->flush();
    $notifications = new Notifications;
    $notifications->mount();
    $notifications->pullNotifications();

    // The plain text beside the address of each server an agent connects to.
    expect($notifications->notifications->last()?->getBody())->toMatch('/^<code>[^<]+<\/code>/')
        ->toContain(config('mcp-bridge.servers.default.name').': '.url(config('mcp-bridge.servers.default.path')));

    expect($token?->tokenable_id)->toBe(1)
        ->and($token?->scopes)->toBe(['courses:read'])
        ->and($token?->client)->toBe('claude-code')
        ->and($token?->expires_at)->not->toBeNull();
})->skip(! $installed, 'filament/filament is not installed');

it('lists only the signed-in user own tokens, and revokes one', function (): void {
    $owner = tokenOwner(1);
    $other = tokenOwner(2);

    $mine = $owner->createMcpToken('Claude', ['courses:read'])->accessToken;
    $theirs = $other->createMcpToken('n8n', ['*'])->accessToken;

    Livewire::actingAs($owner)
        ->test(McpTokens::class)
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$theirs])
        ->callTableAction('revoke', $mine);

    // Revoked, not deleted: the audit trail still has something to name.
    expect($mine->fresh()?->isUsable())->toBeFalse()
        ->and($theirs->fresh()?->isUsable())->toBeTrue();
})->skip(! $installed, 'filament/filament is not installed');
