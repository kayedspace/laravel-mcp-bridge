<?php

declare(strict_types=1);

use Filament\Panel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Filament\Pages\ManageMcpTokens;
use KayedSpace\McpBridge\Filament\Pages\McpTokens;
use KayedSpace\McpBridge\Filament\Widgets\McpConnections;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Livewire\Livewire;

function connectedPerson(int $id): AgentUser
{
    return AgentUser::query()->create(['id' => $id, 'name' => "Person {$id}", 'email' => "person{$id}@example.com", 'password' => 'x']);
}

/** An access token a client holds for a person, with the refresh token it came with. */
function connection(AgentUser $person, string $client, ?Carbon $expires = null, ?Carbon $refreshExpires = null, bool $refreshRevoked = false): Token
{
    $id = Str::random(40);

    DB::table('oauth_access_tokens')->insert(['id' => $id, 'user_id' => $person->id, 'client_id' => $client, 'revoked' => false, 'created_at' => now(), 'updated_at' => now(), 'expires_at' => $expires ?? now()->addDay()]);
    DB::table('oauth_refresh_tokens')->insert(['id' => Str::random(40), 'access_token_id' => $id, 'revoked' => $refreshRevoked, 'expires_at' => $refreshExpires ?? now()->addMonth()]);

    return Passport::token()->newQuery()->findOrFail($id);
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
    Schema::create('oauth_clients', function ($table): void {
        $table->uuid('id')->primary();
        $table->nullableMorphs('owner');
        $table->string('name');
        $table->string('secret')->nullable();
        $table->string('provider')->nullable();
        $table->text('redirect_uris');
        $table->text('grant_types');
        $table->boolean('revoked');
        $table->timestamps();
    });
    Schema::create('oauth_access_tokens', function ($table): void {
        $table->char('id', 80)->primary();
        $table->foreignId('user_id')->nullable()->index();
        $table->foreignUuid('client_id');
        $table->string('name')->nullable();
        $table->text('scopes')->nullable();
        $table->boolean('revoked');
        $table->timestamps();
        $table->dateTime('expires_at')->nullable();
    });
    Schema::create('oauth_refresh_tokens', function ($table): void {
        $table->char('id', 80)->primary();
        $table->char('access_token_id', 80)->index();
        $table->boolean('revoked');
        $table->dateTime('expires_at')->nullable();
    });
    createAuditTable();
    createTokensTable();

    $this->client = (string) Str::uuid();
    DB::table('oauth_clients')->insert(['id' => $this->client, 'name' => 'Claude.ai', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false]);

    config()->set('auth.providers.users.model', AgentUser::class);
    Gate::define('viewMcpBridge', fn (): bool => true);
    Gate::define('manageMcpTokens', fn (AgentUser $user): bool => $user->id === 1);
});

afterEach(fn () => AgentUser::clearBootedModels());

it('shows a person their own live connections under their tokens, and revokes access and refresh together', function (): void {
    $me = connectedPerson(2);
    $mine = connection($me, $this->client);
    $expired = connection($me, $this->client, now()->subMinute(), refreshExpires: now()->subMinute());
    $theirs = connection(connectedPerson(3), $this->client);

    Livewire::actingAs($me)->test(McpTokens::class)->assertSeeLivewire(McpConnections::class);

    $widget = Livewire::actingAs($me)
        ->test(McpConnections::class, ['page' => McpTokens::class])
        ->assertCanSeeTableRecords([$mine])
        ->assertCanNotSeeTableRecords([$expired, $theirs])
        ->assertSee('Claude.ai');

    $mine->revoke();
    $mine->refreshToken()->update(['revoked' => true]);
    $replacement = connection($me, $this->client);

    $widget->callTableAction('revoke', $mine);

    expect($replacement->fresh()?->revoked)->toBeTrue()
        ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $replacement->id)->value('revoked'))->toBeTruthy()
        ->and($theirs->fresh()?->revoked)->toBeFalse();
});

it('keeps a connection listed and revocable past its access token while its refresh token can still renew it', function (): void {
    $me = connectedPerson(2);
    $expiry = now()->startOfSecond()->addDays(90);
    $renewable = connection($me, $this->client, now()->subDay(), refreshExpires: $expiry);
    $lapsed = connection($me, $this->client, now()->subDay(), refreshExpires: now()->subMinute());
    $cut = connection($me, $this->client, now()->subDay(), refreshRevoked: true);

    Livewire::actingAs($me)
        ->test(McpConnections::class, ['page' => McpTokens::class])
        ->assertCanSeeTableRecords([$renewable])
        ->assertCanNotSeeTableRecords([$lapsed, $cut])
        ->assertTableColumnStateSet('connection_expires_at', $expiry, $renewable)
        ->callTableAction('revoke', $renewable);

    expect($renewable->fresh()?->revoked)->toBeTrue()
        ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $renewable->id)->value('revoked'))->toBeTruthy();
});

it('shows an administrator everyone\'s connections their owner query returns, with the person and the last call', function (): void {
    $admin = connectedPerson(1);
    $shown = connection(connectedPerson(2), $this->client);
    $hidden = connection(connectedPerson(3), $this->client);
    McpAuditEntry::query()->forceCreate(['tool' => 'list_orders', 'source' => 'route', 'server' => 'default', 'outcome' => 'allowed', 'request_id' => 'r', 'arguments' => [], 'duration_ms' => 1, 'token_type' => Passport::token()->getMorphClass(), 'token_id' => $shown->id, 'created_at' => '2026-12-15 10:00:00']);
    AgentUser::addGlobalScope('tenant', fn (Builder $query) => $query->where('id', '!=', 3));

    $widget = Livewire::actingAs($admin)
        ->test(McpConnections::class, ['page' => ManageMcpTokens::class])
        ->assertCanSeeTableRecords([$shown])
        ->assertCanNotSeeTableRecords([$hidden])
        ->assertSee('person2@example.com')
        ->assertTableColumnStateSet('last_used', '2026-12-15 10:00:00', $shown);

    try {
        $widget->callTableAction('revoke', $hidden);
    } catch (Throwable) {
        // A record the table cannot find is refused; either way it stays.
    }

    expect($hidden->fresh()?->revoked)->toBeFalse();

    $replacement = connection(AgentUser::query()->findOrFail(2), $this->client);
    $widget->callTableAction('revoke', $shown);

    expect($shown->fresh()?->revoked)->toBeTrue()
        ->and($replacement->fresh()?->revoked)->toBeTrue()
        ->and($hidden->fresh()?->revoked)->toBeFalse();
});

it('shows nothing to someone the page itself would refuse', function (): void {
    $person = connectedPerson(2);
    $theirs = connection(connectedPerson(3), $this->client);

    Livewire::actingAs($person)
        ->test(McpConnections::class, ['page' => ManageMcpTokens::class])
        ->assertCanNotSeeTableRecords([$theirs]);
});
