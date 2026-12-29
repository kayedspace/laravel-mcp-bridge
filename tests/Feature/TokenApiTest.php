<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\RouteTarget;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\McpBridgeServiceProvider;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Policies\McpTokenPolicy;
use KayedSpace\McpBridge\Security\OAuthServers;
use KayedSpace\McpBridge\Tests\Fixtures\ContextualUser;
use KayedSpace\McpBridge\Tests\Fixtures\Member;
use KayedSpace\McpBridge\Tests\Fixtures\OAuthPerson;
use KayedSpace\McpBridge\Tests\Fixtures\OAuthStaff;
use KayedSpace\McpBridge\Tests\Fixtures\OAuthStaffMember;
use KayedSpace\McpBridge\Tests\Fixtures\SanctumAgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;
use Laravel\Passport\Passport;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\TransientToken;

/**
 * The routes exist only when the API is on, and that is read at boot, so the
 * provider is booted again with it on, which is what an application turning
 * it on gets.
 *
 * @param  array<string, mixed>  $config
 */
function enableTokenApi(array $config = []): void
{
    config(['mcp-bridge.api.enabled' => true, ...$config]);

    app()->register(McpBridgeServiceProvider::class, force: true);
}

/**
 * A Passport access token a client holds, with the refresh token it came with.
 *
 * @param  list<string>  $scopes
 */
function oauthConnection(int|string $user, string $client, array $scopes = ['mcp:use'], ?Carbon $expires = null, bool $revoked = false, ?Carbon $refreshExpires = null, bool $refreshRevoked = false): string
{
    // The length Passport writes, which fills the char(80) column PostgreSQL would otherwise pad.
    $id = bin2hex(random_bytes(40));

    DB::table('oauth_access_tokens')->insert(['id' => $id, 'user_id' => $user, 'client_id' => $client, 'scopes' => json_encode($scopes), 'revoked' => $revoked, 'created_at' => now(), 'updated_at' => now(), 'expires_at' => $expires ?? now()->addDay()]);
    DB::table('oauth_refresh_tokens')->insert(['id' => bin2hex(random_bytes(40)), 'access_token_id' => $id, 'revoked' => $refreshRevoked, 'expires_at' => $refreshExpires ?? now()->addMonth()]);

    return $id;
}

beforeEach(function (): void {
    createTokensTable();

    Schema::create('members', function ($table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->string('api_token')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    $this->member = Member::query()->create(['name' => 'Mia', 'email' => 'mia@example.com', 'password' => 'x']);
    $this->other = Member::query()->create(['name' => 'Omar', 'email' => 'omar@example.com', 'password' => 'x']);

    // One tool declaring `courses:read`, so the manifest has a scope to offer.
    app(ManifestRepository::class)->write([definition()]);
});

it('registers no route until it is switched on', function (): void {
    $routes = fn (): array => array_filter(
        Route::getRoutes()->getRoutes(),
        fn (RoutingRoute $route): bool => str_starts_with((string) $route->getName(), 'mcp-bridge.api.'),
    );

    expect($routes())->toBe([]);
    $this->actingAs($this->member, 'sanctum')->getJson('/mcp-bridge/api/tokens')->assertNotFound();

    enableTokenApi();

    expect($routes())->toHaveCount(6);
});

it('asks the panel\'s rule, so it is closed outside local until viewMcpBridge allows', function (): void {
    enableTokenApi();
    $mine = McpToken::issue($this->member, 'Mine', ['*'])->accessToken;

    $this->actingAs($this->member, 'sanctum');
    $this->getJson('/mcp-bridge/api/tokens')->assertForbidden();
    $this->getJson('/mcp-bridge/api/activity')->assertForbidden();
    $this->deleteJson("/mcp-bridge/api/tokens/{$mine->getKey()}")->assertForbidden();

    // Refused before the body is read, so an empty one is a 403 and not a 422.
    $this->postJson('/mcp-bridge/api/tokens', [])->assertForbidden();

    Gate::define('viewMcpBridge', fn (Member $user): bool => $user->email === 'mia@example.com');

    $this->getJson('/mcp-bridge/api/tokens')->assertOk();
    $this->actingAs($this->other, 'sanctum')->getJson('/mcp-bridge/api/tokens')->assertForbidden();
    expect($mine->fresh()?->revoked_at)->toBeNull();
});

describe('with the gate open', function (): void {
    beforeEach(function (): void {
        enableTokenApi();
        Gate::define('viewMcpBridge', fn (): bool => true);
    });

    it('refuses a caller holding a token it was not issued for, so a narrow credential cannot mint a wide one', function (): void {
        $policy = app(McpTokenPolicy::class);
        $person = fn (array $abilities): SanctumAgentUser => (new SanctumAgentUser)->forceFill(['id' => 1])
            ->withAccessToken(new PersonalAccessToken(['abilities' => $abilities]));

        $agent = $this->member->withMcpToken(McpToken::issue($this->member, 'Claude', ['*'])->accessToken);

        expect($policy->create($person(['orders:read'])))->toBeFalse()
            ->and($policy->viewAny($person(['orders:read'])))->toBeFalse()
            ->and($policy->create($agent))->toBeFalse()
            ->and($policy->create($person([McpTokenPolicy::ABILITY])))->toBeTrue()
            ->and($policy->create($person(['*'])))->toBeTrue()
            ->and($policy->create((new SanctumAgentUser)->withAccessToken(new TransientToken)))->toBeTrue();
    });

    it('lists only the caller\'s tokens, never their hash, with the scopes tools declare', function (): void {
        $mine = McpToken::issue($this->member, 'Mine', ['courses:read']);
        McpToken::issue($this->other, 'Theirs', ['*']);

        $this->actingAs($this->member, 'sanctum')->getJson('/mcp-bridge/api/tokens')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Mine')
            ->assertJsonPath('data.0.scopes', ['courses:read'])
            ->assertJsonMissingPath('data.0.token')
            ->assertJsonPath('meta.scopes', ['courses:read'])
            ->assertDontSee($mine->accessToken->token)
            ->assertDontSee($mine->plainText);
    });

    it('issues a token and returns its plain text once', function (): void {
        $response = $this->actingAs($this->member, 'sanctum')->postJson('/mcp-bridge/api/tokens', [
            'name' => 'Claude',
            'scopes' => ['courses:read', 'courses:read'],
            'client' => 'claude-code',
            'expires_in_days' => 30,
        ]);

        $plain = $response->assertCreated()->json('plain_text');
        $token = McpToken::query()->whereMorphedTo('tokenable', $this->member)->sole();

        expect($plain)->toStartWith('mcpb_')
            ->and(McpToken::findByPlainText($plain)?->is($token))->toBeTrue()
            ->and($token->scopes)->toBe(['courses:read'])
            ->and($token->client)->toBe('claude-code')
            ->and($token->expires_at?->isSameDay(now()->addDays(30)))->toBeTrue();

        $response->assertJsonPath('data.name', 'Claude')->assertJsonMissingPath('data.token')
            ->assertJsonPath('servers', [
                ['key' => 'default', 'name' => config('mcp-bridge.servers.default.name'), 'url' => url('/mcp')],
                ['key' => 'ops', 'name' => config('mcp-bridge.servers.ops.name'), 'url' => url('/mcp/ops')],
            ]);

        $this->getJson('/mcp-bridge/api/tokens')->assertOk()->assertDontSee($plain)->assertDontSee($token->token);
    });

    it('stops issuing under api.issue = false, and still lists and revokes', function (): void {
        $mine = McpToken::issue($this->member, 'Mine', ['courses:read'])->accessToken;
        $this->actingAs($this->member, 'sanctum');

        $this->getJson('/mcp-bridge/api/tokens')->assertJsonPath('meta.issue', true);

        config(['mcp-bridge.api.issue' => false]);

        $this->getJson('/mcp-bridge/api/tokens')->assertOk()->assertJsonPath('meta.issue', false)->assertJsonCount(1, 'data');
        $this->postJson('/mcp-bridge/api/tokens', ['name' => 'Claude'])->assertForbidden();
        $this->deleteJson("/mcp-bridge/api/tokens/{$mine->getKey()}")->assertOk();

        expect(McpToken::query()->count())->toBe(1);
    });

    it('shapes a token the same way in every response, and never with its hash or owner', function (): void {
        $this->actingAs($this->member, 'sanctum');

        // Strict, as an application may be: the token just saved has not
        // loaded the columns the insert left to the database.
        Model::preventAccessingMissingAttributes();

        try {
            $issued = $this->postJson('/mcp-bridge/api/tokens', ['name' => 'Claude'])->assertCreated()->json('data');
        } finally {
            Model::preventAccessingMissingAttributes(false);
        }

        $listed = $this->getJson('/mcp-bridge/api/tokens')->json('data.0');
        $revoked = $this->deleteJson("/mcp-bridge/api/tokens/{$issued['id']}")->json('data');

        $keys = ['id', 'name', 'scopes', 'client', 'usable', 'last_used_at', 'expires_at', 'revoked_at', 'created_at'];

        expect(array_keys($issued))->toBe($keys)
            ->and(array_keys($listed))->toBe($keys)
            ->and(array_keys($revoked))->toBe($keys)
            ->and($listed['usable'])->toBeTrue()
            ->and($revoked['usable'])->toBeFalse()
            ->and($revoked['revoked_at'])->not->toBeNull();
    });

    it('refuses a scope no tool declares, and the panel\'s field for typing one', function (): void {
        $this->actingAs($this->member, 'sanctum');

        $this->postJson('/mcp-bridge/api/tokens', ['name' => 'Claude', 'scopes' => ['courses:read', 'reports:read']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['scopes.1'])
            ->assertJsonMissingValidationErrors(['scopes.0']);

        $this->postJson('/mcp-bridge/api/tokens', ['name' => 'Claude', 'other_scopes' => 'reports:read'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['other_scopes']);

        expect(McpToken::query()->count())->toBe(0);

        $this->postJson('/mcp-bridge/api/tokens', ['name' => 'All', 'scopes' => ['*', 'courses:read']])->assertCreated();

        expect(McpToken::query()->sole()->scopes)->toBe(['*']);
    });

    it('requires an expiry within tokens.max_lifetime when one is set', function (): void {
        config()->set('mcp-bridge.tokens.max_lifetime', '30d');
        $this->actingAs($this->member, 'sanctum');

        $this->postJson('/mcp-bridge/api/tokens', ['name' => 'Claude', 'expires_in_days' => 60])
            ->assertUnprocessable()->assertJsonValidationErrors(['expires_in_days']);
        $this->postJson('/mcp-bridge/api/tokens', ['name' => 'Claude'])
            ->assertUnprocessable()->assertJsonValidationErrors(['expires_in_days']);

        expect(McpToken::query()->count())->toBe(0);
    });

    it('binds a token to the current tenant whatever the body sends, and refuses where there is none', function (): void {
        app()->bind(ResolvesTenant::class, TenantResolver::class);
        $this->actingAs($this->member, 'sanctum');

        TenantResolver::$answer = 'a';
        $this->postJson('/mcp-bridge/api/tokens', ['name' => 'Claude', 'binding' => 'b'])->assertCreated();

        expect(McpToken::query()->sole()->binding)->toBe('a');

        TenantResolver::$answer = null;
        $this->postJson('/mcp-bridge/api/tokens', ['name' => 'Claude'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name' => 'identifies no tenant']);
    });

    it('revokes the caller\'s own token, and answers 403 for someone else\'s', function (): void {
        $mine = McpToken::issue($this->member, 'Mine', ['*'])->accessToken;
        $theirs = McpToken::issue($this->other, 'Theirs', ['*'])->accessToken;

        $this->actingAs($this->member, 'sanctum');

        $this->deleteJson("/mcp-bridge/api/tokens/{$mine->getKey()}")
            ->assertOk()
            ->assertJsonPath('data.name', 'Mine')
            ->assertJsonMissingPath('data.token');
        $this->deleteJson("/mcp-bridge/api/tokens/{$theirs->getKey()}")->assertForbidden();
        $this->deleteJson('/mcp-bridge/api/tokens/999999')->assertNotFound();

        expect($mine->fresh()?->revoked_at)->not->toBeNull()
            ->and($theirs->fresh()?->revoked_at)->toBeNull();
    });

    it('lists only the calls made as the caller, newest first, a page at a time', function (): void {
        createAuditTable();
        $mine = McpToken::issue($this->member, 'Mine', ['courses:read'])->accessToken;
        $theirs = McpToken::issue($this->other, 'Theirs', ['*'])->accessToken;

        $call = fn (Member $who, McpToken $token, string $tool, array $extra = []): McpAuditEntry => McpAuditEntry::query()->create([
            'tool' => $tool, 'source' => 'route', 'server' => 'default',
            'actor_type' => $who::class, 'actor_id' => (string) $who->getKey(),
            'token_type' => $token->getMorphClass(), 'token_id' => (string) $token->getKey(),
            'request_id' => uniqid(), 'arguments' => ['per_page' => 2], 'outcome' => 'allowed',
            'context' => ['tenant_secret' => 'kept-in-the-trail'], 'created_at' => now(), ...$extra,
        ]);

        // Made with a Sanctum token as this user: theirs, but its id names
        // nothing in their token list.
        $call($this->member, $mine, 'search_courses', ['token_type' => 'Laravel\\Sanctum\\PersonalAccessToken', 'token_id' => '900']);

        foreach (range(1, 25) as $n) {
            $call($this->member, $mine, "list_courses_{$n}");
        }

        $call($this->other, $theirs, 'purge_courses');

        $response = $this->actingAs($this->member, 'sanctum')->getJson('/mcp-bridge/api/activity')
            ->assertOk()
            ->assertJsonPath('total', 26)
            ->assertJsonCount(25, 'data')
            ->assertJsonPath('data.0.tool', 'list_courses_25')
            ->assertJsonPath('data.0.credential', 'package token')
            ->assertJsonPath('data.0.token_id', (string) $mine->getKey())
            ->assertJsonPath('data.0.arguments', ['per_page' => 2])
            ->assertDontSee('purge_courses')
            ->assertDontSee('kept-in-the-trail');

        expect(array_keys($response->json('data.0')))
            ->toBe(['id', 'tool', 'outcome', 'error_code', 'credential', 'token_id', 'client', 'duration_ms', 'arguments', 'created_at']);

        $this->getJson('/mcp-bridge/api/activity?page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.tool', 'search_courses')
            ->assertJsonPath('data.0.credential', 'Personal Access Token')
            ->assertJsonPath('data.0.token_id', null);
    });

    describe('OAuth connections', function (): void {
        beforeEach(function (): void {
            foreach (['users', 'staff'] as $table) {
                Schema::create($table, function ($table): void {
                    $table->id();
                    $table->string('name');
                    $table->string('email');
                    $table->string('password');
                    $table->timestamps();
                });
            }

            foreach (glob(dirname(__DIR__, 2).'/vendor/laravel/passport/database/migrations/2016_*.php') ?: [] as $migration) {
                (require $migration)->up();
            }

            createAuditTable();

            // People sign in on `web` over `users`, staff on `staff` for the ops server, and both tables count from 1.
            config([
                'auth.providers.users' => ['driver' => 'eloquent', 'model' => OAuthPerson::class],
                'auth.providers.staff' => ['driver' => 'eloquent', 'model' => OAuthStaff::class],
                'auth.guards.staff' => ['driver' => 'session', 'provider' => 'staff'],
                'mcp-bridge.servers.ops.oauth' => ['guard' => 'staff'],
            ]);

            $this->person = OAuthPerson::query()->create(['name' => 'Person', 'email' => 'p@example.com', 'password' => 'x']);
            $this->staff = OAuthStaff::query()->create(['name' => 'Staff', 'email' => 's@example.com', 'password' => 'x']);
            $this->client = (string) Str::uuid();
            DB::table('oauth_clients')->insert(['id' => $this->client, 'name' => 'Claude', 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false]);
        });

        it('lists a bound token for its server\'s people only, with its last call', function (): void {
            expect($this->person->getKey())->toBe($this->staff->getKey());

            $staffs = oauthConnection($this->staff->getKey(), $this->client, ['mcp:use', OAuthServers::SCOPE.'ops']);
            oauthConnection($this->staff->getKey(), $this->client, ['mcp:use', OAuthServers::SCOPE.'ops'], expires: now()->subMinute(), refreshExpires: now()->subMinute());
            oauthConnection($this->staff->getKey(), $this->client, ['mcp:use', OAuthServers::SCOPE.'ops'], revoked: true);
            McpAuditEntry::query()->forceCreate(['tool' => 'list_orders', 'source' => 'route', 'server' => 'ops', 'outcome' => 'allowed', 'request_id' => 'r', 'arguments' => [], 'duration_ms' => 1, 'token_type' => Passport::token()->getMorphClass(), 'token_id' => $staffs, 'created_at' => '2026-12-15 10:00:00']);

            $this->actingAs($this->staff, 'sanctum')->getJson('/mcp-bridge/api/connections')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $staffs)
                ->assertJsonPath('data.0.client', 'Claude')
                ->assertJsonPath('data.0.scopes', ['mcp:use'])
                ->assertJsonPath('data.0.server', 'ops')
                ->assertJsonPath('data.0.last_used_at', fn (string $used): bool => str_starts_with($used, '2026-12-15T10:00:00'));

            $this->actingAs($this->person, 'sanctum')->getJson('/mcp-bridge/api/connections')->assertOk()->assertJsonCount(0, 'data');
        });

        it('lists and revokes a connection past its access token while its refresh token can still renew it', function (): void {
            $scopes = ['mcp:use', OAuthServers::SCOPE.'ops'];
            $renewable = oauthConnection($this->staff->getKey(), $this->client, $scopes, expires: now()->subDay());
            oauthConnection($this->staff->getKey(), $this->client, $scopes, expires: now()->subDay(), refreshExpires: now()->subMinute());
            oauthConnection($this->staff->getKey(), $this->client, $scopes, expires: now()->subDay(), refreshRevoked: true);

            $this->actingAs($this->staff, 'sanctum')->getJson('/mcp-bridge/api/connections')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $renewable);

            $this->deleteJson("/mcp-bridge/api/connections/{$renewable}")->assertOk();

            expect(DB::table('oauth_access_tokens')->where('id', $renewable)->value('revoked'))->toBeTruthy()
                ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $renewable)->value('revoked'))->toBeTruthy();
            $this->getJson('/mcp-bridge/api/connections')->assertOk()->assertJsonCount(0, 'data');
        });

        it('reports the latest usable refresh expiry for the client and account beside each access expiry', function (): void {
            config(['mcp-bridge.servers.default.oauth' => ['guard' => 'web']]);
            $now = now()->startOfSecond();
            $accessExpiry = $now->copy()->subDay();
            $connectionExpiry = $now->copy()->addDays(90);
            $scopes = ['mcp:use', OAuthServers::SCOPE.'ops'];

            $older = oauthConnection($this->staff->getKey(), $this->client, $scopes, expires: $accessExpiry, refreshExpires: $now->copy()->addDays(60));
            $recent = oauthConnection($this->staff->getKey(), $this->client, $scopes, refreshExpires: $now->copy()->addDays(30));
            oauthConnection($this->staff->getKey(), $this->client, $scopes, revoked: true, refreshExpires: $connectionExpiry);
            oauthConnection($this->staff->getKey(), $this->client, $scopes, refreshExpires: $now->copy()->addDays(120), refreshRevoked: true);
            oauthConnection($this->person->getKey(), $this->client, ['mcp:use', OAuthServers::SCOPE.'default'], refreshExpires: $now->copy()->addDays(150));

            $response = $this->actingAs($this->staff, 'sanctum')->getJson('/mcp-bridge/api/connections')
                ->assertOk()->assertJsonCount(3, 'data');
            $connections = collect($response->json('data'))->keyBy('id');

            expect($connections[$older]['expires_at'])->toBe($accessExpiry->toISOString())
                ->and($connections[$older]['connection_expires_at'])->toBe($connectionExpiry->toISOString())
                ->and($connections[$recent]['connection_expires_at'])->toBe($connectionExpiry->toISOString());
        });

        it('uses the access expiry when the connection has no usable refresh token', function (): void {
            $expiry = now()->startOfSecond()->addDay();
            $token = oauthConnection($this->staff->getKey(), $this->client, [OAuthServers::SCOPE.'ops'], expires: $expiry, refreshRevoked: true);

            $this->actingAs($this->staff, 'sanctum')->getJson('/mcp-bridge/api/connections')
                ->assertOk()
                ->assertJsonPath('data.0.id', $token)
                ->assertJsonPath('data.0.connection_expires_at', $expiry->toISOString());

            DB::table('oauth_refresh_tokens')->where('access_token_id', $token)->update(['revoked' => false, 'expires_at' => null]);

            $this->getJson('/mcp-bridge/api/connections')->assertOk()->assertJsonPath('data.0.connection_expires_at', null);
        });

        it('lists a bound token for its server\'s people, whatever provider its client names', function (?string $provider): void {
            $client = (string) Str::uuid();
            DB::table('oauth_clients')->insert(['id' => $client, 'name' => 'Mixed', 'provider' => $provider, 'redirect_uris' => '[]', 'grant_types' => '[]', 'revoked' => false]);
            $staffs = oauthConnection($this->staff->getKey(), $client, ['mcp:use', OAuthServers::SCOPE.'ops']);

            $this->actingAs($this->person, 'sanctum')->getJson('/mcp-bridge/api/connections')->assertJsonCount(0, 'data');
            $this->actingAs($this->staff, 'sanctum')->getJson('/mcp-bridge/api/connections')->assertJsonPath('data.0.id', $staffs);
        })->with(['no provider' => [null], 'another provider' => ['users']]);

        it('revokes a bound token for its server\'s people with its refresh token, and refuses anyone else', function (): void {
            $staffs = oauthConnection($this->staff->getKey(), $this->client, ['mcp:use', OAuthServers::SCOPE.'ops']);

            $this->actingAs($this->person, 'sanctum')->deleteJson("/mcp-bridge/api/connections/{$staffs}")->assertForbidden();
            $this->deleteJson('/mcp-bridge/api/connections/nothing')->assertNotFound();
            $this->actingAs($this->staff, 'sanctum')->deleteJson("/mcp-bridge/api/connections/{$staffs}")->assertOk()->assertJsonPath('data.id', $staffs);

            expect(DB::table('oauth_access_tokens')->where('id', $staffs)->value('revoked'))->toBeTruthy()
                ->and(DB::table('oauth_refresh_tokens')->where('access_token_id', $staffs)->value('revoked'))->toBeTruthy();
        });

        it('lists an unbound token for nobody where two user tables share ids, whatever its client names or the guard the request signs in on', function (?string $provider, string $signsIn): void {
            // A client naming the staff provider says nothing of who approved through it: here a person did.
            // The request's guard becomes the default, which once stood for the consent guard.
            config(['auth.guards.sanctum.provider' => $signsIn]);
            $client = (string) Str::uuid();
            DB::table('oauth_clients')->insert(['id' => $client, 'name' => 'Mixed', 'provider' => $provider, 'redirect_uris' => '[]', 'grant_types' => '["authorization_code"]', 'revoked' => false]);
            $token = oauthConnection($this->person->getKey(), $client);

            foreach ([$this->person, $this->staff] as $user) {
                $this->actingAs($user, 'sanctum')->getJson('/mcp-bridge/api/connections')->assertJsonCount(0, 'data');
                $this->deleteJson("/mcp-bridge/api/connections/{$token}")->assertForbidden();
            }
        })->with([
            'a client naming the staff provider' => ['staff', 'users'],
            'a client naming the people provider' => ['users', 'users'],
            'a client naming none, signed in on a guard reading staff' => [null, 'staff'],
        ]);

        it('tells apart two models whose class extends the other, on tables of their own', function (): void {
            config([
                'auth.providers.staff' => ['driver' => 'eloquent', 'model' => OAuthStaffMember::class],
                'mcp-bridge.servers.default.oauth' => ['guard' => 'web'],
            ]);
            $people = oauthConnection($this->person->getKey(), $this->client, ['mcp:use', OAuthServers::SCOPE.'default']);
            $staffs = oauthConnection($this->staff->getKey(), $this->client, ['mcp:use', OAuthServers::SCOPE.'ops']);

            $this->actingAs(OAuthStaffMember::query()->findOrFail($this->staff->getKey()), 'sanctum')->getJson('/mcp-bridge/api/connections')
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $staffs);
            $this->deleteJson("/mcp-bridge/api/connections/{$people}")->assertForbidden();
            $this->actingAs($this->person, 'sanctum')->getJson('/mcp-bridge/api/connections')
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $people);
        });

        it('lists nothing for, and lets revoke nothing to, someone no user provider reads', function (): void {
            $token = oauthConnection($this->member->getKey(), $this->client);

            $this->actingAs($this->member, 'sanctum')->getJson('/mcp-bridge/api/connections')->assertOk()->assertJsonCount(0, 'data');
            $this->deleteJson("/mcp-bridge/api/connections/{$token}")->assertForbidden();
        });

        it('lists and revokes every connection by its user id where one user table is all there is', function (?string $provider): void {
            config([
                'auth.providers' => ['users' => ['driver' => 'eloquent', 'model' => OAuthPerson::class]],
                'auth.guards.staff' => null,
                'mcp-bridge.servers.ops.oauth' => ['guard' => 'web'],
            ]);
            $client = (string) Str::uuid();
            DB::table('oauth_clients')->insert(['id' => $client, 'name' => 'Mixed', 'provider' => $provider, 'redirect_uris' => '[]', 'grant_types' => '["authorization_code","personal_access","password"]', 'revoked' => false]);
            $unbound = oauthConnection($this->person->getKey(), $client);
            $bound = oauthConnection($this->person->getKey(), $client, ['mcp:use', OAuthServers::SCOPE.'ops']);

            $this->actingAs($this->person, 'sanctum')->getJson('/mcp-bridge/api/connections')->assertJsonCount(2, 'data');
            $this->deleteJson("/mcp-bridge/api/connections/{$unbound}")->assertOk();
            $this->deleteJson("/mcp-bridge/api/connections/{$bound}")->assertOk();
        })->with(['no provider' => [null], 'its provider' => ['users']]);

        it('reads a provider whose model cannot be built as another user table, rather than failing', function (): void {
            config([
                'auth.providers' => ['users' => ['driver' => 'eloquent', 'model' => OAuthPerson::class], 'tenants' => ['driver' => 'eloquent', 'model' => ContextualUser::class]],
                'auth.guards.staff' => null,
                'mcp-bridge.servers.ops.oauth' => ['guard' => 'web'],
            ]);
            $unbound = oauthConnection($this->person->getKey(), $this->client);
            $bound = oauthConnection($this->person->getKey(), $this->client, ['mcp:use', OAuthServers::SCOPE.'ops']);

            $this->actingAs($this->person, 'sanctum')->getJson('/mcp-bridge/api/connections')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $bound);
            $this->deleteJson("/mcp-bridge/api/connections/{$unbound}")->assertForbidden();
        });
    });
});

it('keeps its endpoints out of discovery in every mode, so an agent cannot mint itself a token', function (): void {
    enableTokenApi(['mcp-bridge.api.prefix' => 'api/mcp-bridge', 'mcp-bridge.mode' => 'opt-out']);

    $result = app(ManifestCompiler::class)->compile();

    $targets = array_filter($result->definitions, fn (ToolDefinition $definition): bool => $definition->target instanceof RouteTarget
        && str_starts_with((string) $definition->target->routeName, 'mcp-bridge.api.'));

    expect($targets)->toBe([])
        ->and($result->refusals['route:mcp-bridge.api.tokens.store:POST'][0]->code ?? null)->toBe('MCP_BRIDGE_IGNORED')
        ->and($result->refusals['route:mcp-bridge.api.connections.destroy:DELETE'][0]->code ?? null)->toBe('MCP_BRIDGE_IGNORED')
        ->and($result->refusals['route:mcp-bridge.api.activity:GET'][0]->code ?? null)->toBe('MCP_BRIDGE_IGNORED');
});

it('keeps the panel out of discovery too, even under a discovered prefix', function (): void {
    config(['mcp-bridge.panel.path' => 'api/mcp-bridge-panel', 'mcp-bridge.mode' => 'opt-out']);
    app()->register(McpBridgeServiceProvider::class, force: true);

    $result = app(ManifestCompiler::class)->compile();

    expect(array_filter($result->definitions, fn (ToolDefinition $definition): bool => $definition->target instanceof RouteTarget
        && str_starts_with((string) $definition->target->routeName, 'mcp-bridge.panel.')))->toBe([])
        ->and($result->refusals['route:mcp-bridge.panel.tokens.store:POST'][0]->code ?? null)->toBe('MCP_BRIDGE_IGNORED')
        ->and($result->refusals['route:mcp-bridge.panel.activity:GET'][0]->code ?? null)->toBe('MCP_BRIDGE_IGNORED');
});
