<?php

declare(strict_types=1);

/*
 * Each MCP server with its own OAuth sign-in, driven through Passport's real
 * routes: the consent screen, the sign-in it sends a guest to, approve, the
 * token exchange, a refresh, and the token on both servers. Two user tables
 * share ids, so a token taken to the wrong server would be someone else.
 */

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Routing\Route as RegisteredRoute;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use KayedSpace\McpBridge\Http\Middleware\EnsureMcpAccess;
use KayedSpace\McpBridge\Http\Middleware\EnsureOAuthServer;
use KayedSpace\McpBridge\McpBridgeServiceProvider;
use KayedSpace\McpBridge\Security\OAuthServers;
use KayedSpace\McpBridge\Security\ScopeRepository;
use KayedSpace\McpBridge\Tests\Fixtures\OAuthPerson;
use KayedSpace\McpBridge\Tests\Fixtures\OAuthStaff;
use Laravel\Passport\Bridge\ScopeRepository as PassportScopeRepository;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;

/**
 * Passport and both servers as an application sets them up: `default` for
 * the people on `users`, `ops` for the staff, each authenticating OAuth
 * tokens with a Passport guard over its own table.
 *
 * @param  array<string, mixed>|null  $people  `servers.default.oauth`
 * @param  array<string, mixed>|null  $staff  `servers.ops.oauth`
 */
function oauthServers(?array $people, ?array $staff, ?string $passportGuard = null): string
{
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $private);

    config([
        'passport.private_key' => $private,
        'passport.public_key' => openssl_pkey_get_details($key)['key'],
        'passport.guard' => $passportGuard,
        'passport.middleware' => [EnsureMcpAccess::class],
        'auth.defaults.guard' => 'web',
        'auth.providers.users' => ['driver' => 'eloquent', 'model' => OAuthPerson::class],
        'auth.providers.staff' => ['driver' => 'eloquent', 'model' => OAuthStaff::class],
        'auth.guards.web' => ['driver' => 'session', 'provider' => 'users'],
        'auth.guards.staff' => ['driver' => 'session', 'provider' => 'staff'],
        'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
        'auth.guards.api-staff' => ['driver' => 'passport', 'provider' => 'staff'],
        'mcp-bridge.servers.default.name' => 'People Server',
        'mcp-bridge.servers.default.oauth' => $people,
        'mcp-bridge.servers.ops.name' => 'Staff Server',
        'mcp-bridge.servers.ops.oauth' => $staff,
    ]);

    app('router')->middlewareGroup('web', [EncryptCookies::class, AddQueuedCookiesToResponse::class, StartSession::class]);
    app()->register(PassportServiceProvider::class);
    Passport::tokensCan(['mcp:use' => 'Use MCP server']);

    // A consent screen that shows what the person is asked to approve.
    Passport::authorizationView(fn (array $parameters): string => implode('|', [
        'consent',
        $parameters['authToken'],
        $parameters['user']->getAuthIdentifier().':'.$parameters['user']::class,
        implode(',', array_map(fn ($scope): string => $scope->description, $parameters['scopes'])),
        (string) $parameters['request']->attributes->get(OAuthServers::ATTRIBUTE),
    ]));

    foreach (['users', 'staff'] as $table) {
        Schema::create($table, function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    foreach (glob(dirname(__DIR__, 2).'/vendor/laravel/passport/database/migrations/2016_*.php') ?: [] as $migration) {
        (require $migration)->up();
    }

    // The package's own endpoints, authenticated by Passport's guard for each table.
    foreach (app('router')->getRoutes()->getRoutes() as $route) {
        /** @var RegisteredRoute $route */
        if (in_array($route->uri(), ['mcp', 'mcp/ops'], true) && in_array('POST', $route->methods(), true)) {
            $middleware = array_map(
                fn (mixed $entry): mixed => $entry === 'auth:mcp-bridge' ? ($route->uri() === 'mcp' ? 'auth:api' : 'auth:api-staff') : $entry,
                (array) ($route->getAction()['middleware'] ?? []),
            );
            $route->setAction([...$route->getAction(), 'middleware' => $middleware]);
            $route->computedMiddleware = null;
        }
    }

    return (string) app(ClientRepository::class)->createAuthorizationCodeGrantClient('Claude', ['https://client.test/callback'], confidential: false)->getKey();
}

/** @return array{0: string, 1: string} the verifier and its challenge */
function pkce(): array
{
    $verifier = Str::random(64);

    return [$verifier, strtr(rtrim(base64_encode(hash('sha256', $verifier, true)), '='), '+/', '-_')];
}

/**
 * The consent screen a client opens, for the resource it names.
 *
 * @param  array<string, string>  $extra
 */
function consent(string $client, ?string $resource, string $challenge, array $extra = []): TestResponse
{
    nextRequest();

    return test()->get('/oauth/authorize?'.http_build_query(array_filter([
        'client_id' => $client,
        'redirect_uri' => 'https://client.test/callback',
        'response_type' => 'code',
        'scope' => 'mcp:use',
        'state' => 'state',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'resource' => $resource === null ? null : "http://localhost{$resource}",
        ...$extra,
    ])));
}

/**
 * Approved on the consent screen, and the code exchanged for tokens.
 *
 * @return array{access_token: string, refresh_token: string, scope?: string}
 */
function approved(string $client, ?string $resource, array $extra = []): array
{
    [$verifier, $challenge] = pkce();

    $redirect = consent($client, $resource, $challenge, $extra);

    // Passport skips the screen for what the person already approved.
    if (! $redirect->isRedirect()) {
        $authToken = explode('|', (string) $redirect->assertOk()->getContent())[1];

        nextRequest();
        $redirect = test()->post('/oauth/authorize', ['state' => 'state', 'client_id' => $client, 'auth_token' => $authToken]);
    }

    expect((string) $redirect->headers->get('Location'))->toStartWith('https://client.test/callback');
    parse_str((string) parse_url((string) $redirect->headers->get('Location'), PHP_URL_QUERY), $query);

    return exchanged([
        'grant_type' => 'authorization_code',
        'client_id' => $client,
        'redirect_uri' => 'https://client.test/callback',
        'code_verifier' => $verifier,
        'code' => $query['code'],
    ]);
}

/**
 * @param  array<string, mixed>  $body
 * @return array{access_token: string, refresh_token: string}
 */
function exchanged(array $body): array
{
    nextRequest();

    return test()->post('/oauth/token', $body)->assertOk()->json();
}

function listsOn(string $path, string $token): TestResponse
{
    nextRequest();

    return test()->postJson($path, [
        'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list',
        'params' => ['_meta' => ['io.modelcontextprotocol/protocolVersion' => '2026-07-28', 'io.modelcontextprotocol/clientCapabilities' => [], 'io.modelcontextprotocol/clientInfo' => ['name' => 'pest', 'version' => '1']]],
    ], ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list', 'Authorization' => "Bearer {$token}"]);
}

/** A request starts from the application's own auth settings, as it does outside a test. */
function nextRequest(): void
{
    config(['auth.defaults.guard' => 'web']);
    auth()->forgetGuards();
}

function signedIn(Authenticatable $user, string $guard): void
{
    Auth::guard($guard)->login($user);
}

it('puts the server check last on every server endpoint', function (): void {
    foreach (['mcp' => 'default', 'mcp/ops' => 'ops'] as $uri => $server) {
        $route = app('router')->getRoutes()->match(Request::create("/{$uri}", 'POST'));

        expect(app('router')->gatherRouteMiddleware($route))->toContain(EnsureOAuthServer::class.':'.$server);
    }
});

it('signs each server in on its own guard and binds the token to that server alone', function (): void {
    $client = oauthServers(['guard' => 'web', 'login' => '/login'], ['guard' => 'staff', 'login' => '/staff/login']);
    $person = OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']);
    $staff = OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']);

    // Same id on both tables: the token must name the right one.
    expect($person->getKey())->toBe($staff->getKey());

    // A guest is sent to the sign-in of the server the client named.
    [, $challenge] = pkce();
    consent($client, '/mcp/ops', $challenge)->assertRedirect(url('/staff/login'));
    consent($client, '/mcp', $challenge)->assertRedirect(url('/login'));

    // One browser signed in to both: each approval follows the server it names.
    signedIn($person, 'web');
    signedIn($staff, 'staff');

    [, $challenge] = pkce();
    expect(explode('|', (string) consent($client, '/mcp/ops', $challenge)->assertOk()->getContent()))
        ->sequence(
            fn ($line) => $line->toBe('consent'),
            fn ($line) => $line->not->toBeEmpty(),
            fn ($line) => $line->toBe($staff->getKey().':'.OAuthStaff::class),
            fn ($line) => $line->toBe('Use MCP server,Use Staff Server'),
            fn ($line) => $line->toBe('ops'),
        );

    $ops = approved($client, '/mcp/ops');

    listsOn('/mcp/ops', $ops['access_token'])->assertOk();
    listsOn('/mcp', $ops['access_token'])->assertUnauthorized()->assertHeader('WWW-Authenticate');

    // The same client for the other server is asked again, for the person.
    [, $challenge] = pkce();
    expect(explode('|', (string) consent($client, '/mcp', $challenge)->assertOk()->getContent())[2])->toBe($person->getKey().':'.OAuthPerson::class);

    $people = approved($client, '/mcp');

    listsOn('/mcp', $people['access_token'])->assertOk();
    listsOn('/mcp/ops', $people['access_token'])->assertUnauthorized();

    // A refresh keeps the server.
    $refreshed = exchanged(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $ops['refresh_token'], 'scope' => 'mcp:use '.OAuthServers::SCOPE.'ops']);

    listsOn('/mcp/ops', $refreshed['access_token'])->assertOk();
    listsOn('/mcp', $refreshed['access_token'])->assertUnauthorized();
});

it('revokes a refreshed credential through the id listed before refresh', function (): void {
    config(['mcp-bridge.api.enabled' => true, 'mcp-bridge.api.middleware' => ['web', 'auth:staff']]);
    app()->register(McpBridgeServiceProvider::class, force: true);
    $client = oauthServers(['guard' => 'web'], ['guard' => 'staff']);
    Gate::define('viewMcpBridge', fn (): bool => true);
    createAuditTable();

    $person = OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']);
    $staff = OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']);
    expect($person->getKey())->toBe($staff->getKey());
    signedIn($person, 'web');
    signedIn($staff, 'staff');

    $people = approved($client, '/mcp');
    $ops = approved($client, '/mcp/ops');

    nextRequest();
    $listed = $this->getJson('/mcp-bridge/api/connections')->assertOk()->assertJsonCount(1, 'data')->json('data.0.id');

    $refreshed = exchanged(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $ops['refresh_token']]);
    listsOn('/mcp/ops', $refreshed['access_token'])->assertOk();

    nextRequest();
    $this->deleteJson("/mcp-bridge/api/connections/{$listed}")->assertOk()->assertJsonPath('data.id', $listed);

    listsOn('/mcp/ops', $refreshed['access_token'])->assertUnauthorized();
    listsOn('/mcp', $people['access_token'])->assertOk();

    nextRequest();
    $this->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $refreshed['refresh_token']])
        ->assertBadRequest()->assertJsonPath('error', 'invalid_grant');
});

it('takes no server a client asks for itself', function (): void {
    $client = oauthServers(['guard' => 'web'], ['guard' => 'staff']);
    signedIn(OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']), 'web');

    // Named on the people's server, asking for the staff's scope as well.
    $token = approved($client, '/mcp', ['scope' => 'mcp:use '.OAuthServers::SCOPE.'ops']);

    listsOn('/mcp', $token['access_token'])->assertOk();
    listsOn('/mcp/ops', $token['access_token'])->assertUnauthorized();

    // Naming no server is Passport's own sign-in, and its token is no server's with one.
    $unbound = approved($client, null, ['scope' => 'mcp:use '.OAuthServers::SCOPE.'default']);

    listsOn('/mcp', $unbound['access_token'])->assertUnauthorized();
    listsOn('/mcp/ops', $unbound['access_token'])->assertUnauthorized();
});

it('keeps a server without a sign-in of its own on Passport\'s, taking tokens approved there', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    signedIn(OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']), 'web');

    // The people's server names no sign-in, so its approval is Passport's, on the default guard.
    $token = approved($client, '/mcp');

    listsOn('/mcp', $token['access_token'])->assertOk();
    listsOn('/mcp/ops', $token['access_token'])->assertUnauthorized();
});

it('keeps the server through a refresh that asks for less', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    $person = OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']);
    $staff = OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']);
    expect($person->getKey())->toBe($staff->getKey());
    signedIn($staff, 'staff');

    $ops = approved($client, '/mcp/ops');
    $narrowed = exchanged(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $ops['refresh_token'], 'scope' => 'mcp:use']);

    // Unbound, it would be the person with the same id on the server without a sign-in of its own.
    listsOn('/mcp', $narrowed['access_token'])->assertUnauthorized();
    listsOn('/mcp/ops', $narrowed['access_token'])->assertOk();
});

it('binds the token though the consent screen is sent a refresh grant type', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');

    $ops = approved($client, '/mcp/ops', ['grant_type' => 'refresh_token']);

    expect(Passport::token()->newQuery()->sole()->scopes)->toContain(OAuthServers::SCOPE.'ops');
    listsOn('/mcp', $ops['access_token'])->assertUnauthorized();
    listsOn('/mcp/ops', $ops['access_token'])->assertOk();
});

it('keeps the server through a client that lists its own allowed scopes, on the code and on a refresh', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    Schema::table('oauth_clients', fn (Blueprint $table) => $table->text('scopes')->nullable());
    DB::table('oauth_clients')->where('id', $client)->update(['scopes' => json_encode(['mcp:use'])]);
    OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');

    $ops = approved($client, '/mcp/ops');

    listsOn('/mcp', $ops['access_token'])->assertUnauthorized();
    listsOn('/mcp/ops', $ops['access_token'])->assertOk();

    $refreshed = exchanged(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $ops['refresh_token']]);

    listsOn('/mcp', $refreshed['access_token'])->assertUnauthorized();
    listsOn('/mcp/ops', $refreshed['access_token'])->assertOk();
});

it('answers an approval for the server it was shown for, though another consent screen failed since, and ends it once refused', function (): void {
    $client = oauthServers(['guard' => 'web'], ['guard' => 'staff']);
    $opsOpen = true;
    Gate::define('accessMcp', function (Authenticatable $user, string $server) use (&$opsOpen): bool {
        return $server === 'default' || $opsOpen;
    });
    signedIn(OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']), 'web');
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');

    [, $challenge] = pkce();
    $authToken = explode('|', (string) consent($client, '/mcp/ops', $challenge)->assertOk()->getContent())[1];
    $opsOpen = false;

    expect(consent((string) Str::uuid(), '/mcp', $challenge)->isSuccessful())->toBeFalse();

    nextRequest();
    test()->post('/oauth/authorize', ['state' => 'state', 'client_id' => $client, 'auth_token' => $authToken])->assertForbidden();

    expect(session('authToken'))->toBeNull()
        ->and(session('authRequest'))->toBeNull()
        ->and(session(EnsureMcpAccess::SESSION))->toBeNull();
});

it('refuses an approval answered by someone other than the person it was shown to, and ends it', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');

    [, $challenge] = pkce();
    $authToken = explode('|', (string) consent($client, '/mcp/ops', $challenge)->assertOk()->getContent())[1];

    signedIn(OAuthStaff::query()->create(['name' => 'Other', 'email' => 'other@example.com', 'password' => 'x']), 'staff');

    nextRequest();
    test()->post('/oauth/authorize', ['state' => 'state', 'client_id' => $client, 'auth_token' => $authToken])->assertForbidden();
    expect(Passport::token()->newQuery()->count())->toBe(0)
        ->and(session('authToken'))->toBeNull()
        ->and(session('authRequest'))->toBeNull()
        ->and(session(EnsureMcpAccess::SESSION))->toBeNull();
});

it('forgets the approval once Passport answers it or refuses its token', function (string $answer): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');
    // A token that names no approval is answered on the default guard.
    signedIn(OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']), 'web');

    [, $challenge] = pkce();
    $authToken = explode('|', (string) consent($client, '/mcp/ops', $challenge)->assertOk()->getContent())[1];

    expect(session(EnsureMcpAccess::SESSION))->toBeArray();

    nextRequest();
    $body = ['state' => 'state', 'client_id' => $client, 'auth_token' => $answer === 'wrong' ? 'wrong' : $authToken];
    $answer === 'deny' ? test()->delete('/oauth/authorize', $body) : test()->post('/oauth/authorize', $body);

    expect(session(EnsureMcpAccess::SESSION))->toBeNull();
})->with(['approve', 'deny', 'wrong']);

it('ends an approval whose server is set up wrongly by the time it is answered', function (string $answer, string $change): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');

    [, $challenge] = pkce();
    $authToken = explode('|', (string) consent($client, '/mcp/ops', $challenge)->assertOk()->getContent())[1];

    $change === 'scope repository'
        ? app()->bind(PassportScopeRepository::class, PassportScopeRepository::class)
        : config(['mcp-bridge.servers.ops.oauth' => ['login' => '/staff/login']]);

    nextRequest();
    $body = ['state' => 'state', 'client_id' => $client, 'auth_token' => $authToken];
    ($answer === 'deny' ? test()->delete('/oauth/authorize', $body) : test()->post('/oauth/authorize', $body))->assertServerError();

    expect(session('authToken'))->toBeNull()
        ->and(session('authRequest'))->toBeNull()
        ->and(session(EnsureMcpAccess::SESSION))->toBeNull()
        ->and(Passport::token()->newQuery()->count())->toBe(0);
})->with(['approve', 'deny'])->with(['scope repository', 'no guard']);

it('asks the person again rather than reuse what someone with the same id approved', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    $person = OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');
    approved($client, '/mcp/ops');

    signedIn($person, 'web');
    [, $challenge] = pkce();

    expect(explode('|', (string) consent($client, '/mcp', $challenge)->assertOk()->getContent())[2])->toBe($person->getKey().':'.OAuthPerson::class);
});

it('puts the default guard back once the consent screen is answered', function (): void {
    $client = oauthServers(['guard' => 'web'], ['guard' => 'staff']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');

    [, $challenge] = pkce();
    consent($client, '/mcp/ops', $challenge)->assertOk();

    expect(config('auth.defaults.guard'))->toBe('web');
});

it('works as before when no server has a sign-in of its own', function (): void {
    $client = oauthServers(null, null, 'web');
    OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']);
    signedIn(OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']), 'web');

    $token = approved($client, '/mcp');

    expect($token['scope'] ?? 'mcp:use')->toBe('mcp:use');
    listsOn('/mcp', $token['access_token'])->assertOk();
    listsOn('/mcp/ops', $token['access_token'])->assertOk();
});

it('asks the accessMcp gate for the server the approval is for', function (): void {
    $client = oauthServers(['guard' => 'web'], ['guard' => 'staff']);
    Gate::define('accessMcp', fn (Authenticatable $user, string $server): bool => $server === 'default');
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');

    [, $challenge] = pkce();
    consent($client, '/mcp/ops', $challenge)->assertForbidden();
});

it('refuses a server\'s consent while the application binds a scope repository that could drop its scope', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');
    app()->bind(PassportScopeRepository::class, PassportScopeRepository::class);
    $this->withoutExceptionHandling();

    [, $challenge] = pkce();
    consent($client, '/mcp/ops', $challenge);
})->throws(RuntimeException::class, ScopeRepository::class);

it('refuses a server\'s consent while its sign-in names no guard, rather than guess one', function (): void {
    $client = oauthServers(null, ['login' => '/staff/login']);
    signedIn(OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']), 'web');
    $this->withoutExceptionHandling();

    [, $challenge] = pkce();
    consent($client, '/mcp/ops', $challenge);
})->throws(RuntimeException::class, 'servers.ops.oauth.guard');

it('keeps a scope repository the application bound before the package, and checks it', function (string $order): void {
    $provider = new McpBridgeServiceProvider(app());

    if ($order === 'before') {
        app()->offsetUnset(PassportScopeRepository::class);
        app()->bind(PassportScopeRepository::class, PassportScopeRepository::class);
        $provider->register();
    } else {
        $provider->register();
        app()->bind(PassportScopeRepository::class, PassportScopeRepository::class);
    }

    expect(app(PassportScopeRepository::class))->not->toBeInstanceOf(ScopeRepository::class)
        ->and(app(OAuthServers::class)->keepsScopes())->toBeFalse();
})->with(['before', 'after']);

it('refuses to refresh a bound token, and only a bound one, while the application binds a scope repository that could drop its scope', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    signedIn(OAuthPerson::query()->create(['name' => 'Person', 'email' => 'person@example.com', 'password' => 'x']), 'web');
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');
    $people = approved($client, '/mcp');
    $ops = approved($client, '/mcp/ops');

    app()->bind(PassportScopeRepository::class, PassportScopeRepository::class);

    exchanged(['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $people['refresh_token']]);
    $issued = Passport::token()->newQuery()->count();
    Log::spy();

    nextRequest();
    test()->post('/oauth/token', ['grant_type' => 'refresh_token', 'client_id' => $client, 'refresh_token' => $ops['refresh_token']])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    expect(Passport::token()->newQuery()->count())->toBe($issued);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, '[ops]') && str_contains($message, ScopeRepository::class));
});

it('refuses to exchange a bound code while the application binds a scope repository that could drop its scope', function (): void {
    $client = oauthServers(null, ['guard' => 'staff']);
    signedIn(OAuthStaff::query()->create(['name' => 'Staff', 'email' => 'staff@example.com', 'password' => 'x']), 'staff');

    [$verifier, $challenge] = pkce();
    $authToken = explode('|', (string) consent($client, '/mcp/ops', $challenge)->assertOk()->getContent())[1];
    nextRequest();
    parse_str((string) parse_url((string) test()->post('/oauth/authorize', ['state' => 'state', 'client_id' => $client, 'auth_token' => $authToken])->headers->get('Location'), PHP_URL_QUERY), $query);

    app()->bind(PassportScopeRepository::class, PassportScopeRepository::class);
    Log::spy();

    nextRequest();
    test()->post('/oauth/token', ['grant_type' => 'authorization_code', 'client_id' => $client, 'redirect_uri' => 'https://client.test/callback', 'code_verifier' => $verifier, 'code' => $query['code']])
        ->assertStatus(400)
        ->assertJsonPath('error', 'invalid_grant');

    expect(Passport::token()->newQuery()->count())->toBe(0);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_contains($message, '[ops]'));
});

it('refuses a server guard Passport would not follow', function (): void {
    $client = oauthServers(null, ['guard' => 'staff'], 'web');
    $this->withoutExceptionHandling();

    [, $challenge] = pkce();
    consent($client, '/mcp/ops', $challenge);
})->throws(RuntimeException::class, 'Set passport.guard to null.');
