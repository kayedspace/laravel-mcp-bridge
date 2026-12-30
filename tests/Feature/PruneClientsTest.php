<?php

declare(strict_types=1);

/*
 * The OAuth clients that registered themselves and were never used, against
 * the ones that only look a little like them.
 */

use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Tests\Fixtures\OAuthPerson;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

beforeEach(function (): void {
    createTokensTable();

    foreach (glob(dirname(__DIR__, 2).'/vendor/laravel/passport/database/migrations/*.php') ?: [] as $migration) {
        (require $migration)->up();
    }

    // As a client that registers itself is stored, long enough ago.
    $this->registered = function (string $name, int $daysAgo = 40): Client {
        $client = app(ClientRepository::class)->createAuthorizationCodeGrantClient($name, ['https://client.test/callback'], confidential: false);
        $client->forceFill(['created_at' => Date::now()->subDays($daysAgo)])->save();

        return $client;
    };

    // Sorted here, since PostgreSQL and SQLite do not put these names in one order.
    $this->left = fn (): array => Client::query()->pluck('name')->sort()->values()->all();
});

it('deletes a client that registered itself and was never used, once it is old enough', function (): void {
    ($this->registered)('Unused');
    ($this->registered)('Recent', 29);

    $this->artisan('mcp-bridge:prune-tokens --unused-clients=30')
        ->expectsOutputToContain('Deleted 1 OAuth clients')
        ->assertSuccessful();

    expect(($this->left)())->toBe(['Recent']);
});

it('keeps a client someone used, owns or made for another purpose', function (): void {
    $token = ($this->registered)('Has a token');
    Passport::token()->newQuery()->forceCreate(['id' => 'a', 'client_id' => $token->getKey(), 'user_id' => 1, 'revoked' => true, 'expires_at' => Date::now()->subDays(35)]);

    $code = ($this->registered)('Has an auth code');
    Passport::authCode()->newQuery()->forceCreate(['id' => 'a', 'client_id' => $code->getKey(), 'user_id' => 1, 'scopes' => '[]', 'revoked' => false]);

    ($this->registered)('Has an owner')->forceFill(['owner_type' => OAuthPerson::class, 'owner_id' => 1])->save();
    ($this->registered)('Has a secret')->forceFill(['secret' => 'secret'])->save();
    ($this->registered)('Signs people in by password')->forceFill(['grant_types' => ['password', 'refresh_token']])->save();
    ($this->registered)('Has no date')->forceFill(['created_at' => null])->save();

    $this->artisan('mcp-bridge:prune-tokens --unused-clients=30')->assertSuccessful();

    expect(($this->left)())->toBe([
        'Has a secret', 'Has a token', 'Has an auth code', 'Has an owner', 'Has no date', 'Signs people in by password',
    ]);
});

it('leaves every client alone unless asked', function (): void {
    ($this->registered)('Unused');

    $this->artisan('mcp-bridge:prune-tokens')->doesntExpectOutputToContain('OAuth clients')->assertSuccessful();

    expect(($this->left)())->toBe(['Unused']);
});

it('names what it would delete, and deletes nothing, when it only pretends', function (): void {
    $client = ($this->registered)('Unused');
    McpToken::query()->forceCreate(['tokenable_type' => 'user', 'tokenable_id' => 1, 'name' => 'Old', 'token' => 'x', 'scopes' => [], 'revoked_at' => Date::now()->subDays(60)]);

    $this->artisan('mcp-bridge:prune-tokens --unused-clients=30 --pretend')
        ->expectsOutputToContain('Would delete 1 tokens')
        ->expectsOutputToContain((string) $client->getKey())
        ->expectsOutputToContain('Would delete 1 OAuth clients')
        ->assertSuccessful();

    expect(($this->left)())->toBe(['Unused'])
        ->and(McpToken::query()->count())->toBe(1);
});

it('deletes nothing at all for an age it cannot read', function (string $days): void {
    ($this->registered)('Unused');
    McpToken::query()->forceCreate(['tokenable_type' => 'user', 'tokenable_id' => 1, 'name' => 'Old', 'token' => 'x', 'scopes' => [], 'revoked_at' => Date::now()->subDays(60)]);

    // Zero would delete the client of a person who is signing in now.
    $this->artisan("mcp-bridge:prune-tokens --unused-clients={$days}")
        ->expectsOutputToContain('--unused-clients')
        ->assertFailed();

    expect(($this->left)())->toBe(['Unused'])
        ->and(McpToken::query()->count())->toBe(1);
})->with(['', '0', '-3', 'soon', '30d']);
