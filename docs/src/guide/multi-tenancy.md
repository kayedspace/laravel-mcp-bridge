# Multi-tenant applications

On an application that serves several tenants from one codebase, an MCP call is a request like any other: the tenancy you initialise from the host or the path is initialised for it, and the guard finds a token's owner through your user model, tenant scope included. Two rules keep that true, and token binding adds a check that still holds when one of them is broken.

## Tenancy runs before authentication

Put the middleware that identifies the tenant before `auth:` on every server:

```php
// config/mcp-bridge.php
'servers' => [
    'default' => [
        'path' => '/mcp',
        'middleware' => [App\Http\Middleware\IdentifyTenant::class, 'auth:mcp-bridge', 'throttle:mcp'],
        // ...
    ],
    'ops' => [
        'path' => '/mcp/ops',
        'middleware' => [App\Http\Middleware\IdentifyTenant::class, 'auth:mcp-bridge', 'throttle:mcp-ops'],
        // ...
    ],
],
```

The guard reads the token's owner through your user model. With the tenant already identified, the tenant scope applies to that read, so a token presented at another tenant's address finds no owner and is refused with a `401` before it is marked used. In the other order, the guard reads the owner while no tenant is set, the scope does nothing, and the owner is found; the tenancy middleware then sets the tenant the host names, and a token from one tenant reads another's records.

If your application sets a middleware priority list (`$middleware->priority()` in `bootstrap/app.php`), put the tenancy middleware ahead of `Authenticate` there too, because Laravel sorts the middleware it lists by that order.

An [upload link](/guide/uploads#an-upload-link) opens a page outside the MCP servers, so add your tenancy middleware to [that page](/guide/uploads#its-address-and-its-page) too.

### OAuth on a tenant's host

With [OAuth](/guide/users-agents#oauth-with-passport), the person signs in and approves the client on the tenant's own host, and the client registers and trades its code for a token there too, so the tenant has to be identified on those routes as on the servers. Passport puts `passport.middleware` on every one of its routes; `Mcp::oauthRoutes()` registers the discovery and registration routes wherever it is called, so call it inside a group:

```php
// config/passport.php
'middleware' => [App\Http\Middleware\IdentifyTenant::class],

// routes/ai.php
Route::middleware(App\Http\Middleware\IdentifyTenant::class)->group(function (): void {
    Mcp::oauthRoutes();
});
```

Without it, a client registered on one tenant's host is stored wherever no tenant is set, and a token issued there belongs to no tenant. The discovery documents name the URLs of the host they are asked on, so each tenant's clients are sent to its own consent screen.

An OAuth token is Passport's, and [binding](#binding-tokens-to-a-tenant) covers only the package's own tokens. Passport's guard finds the token's owner through your user model, so what keeps the token in its tenant is that model's tenant scope, with tenancy running before `auth:`, and nothing else. On a user model with no tenant scope the owner is found at every host, and the token works at every tenant's address. Scope the user model to its tenant, as stancl/tenancy's `BelongsToTenant` does, before you offer OAuth on a multi-tenant application.

## No MCP on a host without a tenant

A host that identifies no tenant, such as a central or marketing domain, leaves the tenant scope doing nothing, so a token from any tenant authenticates there and its calls see every tenant. The MCP servers are routed on every host, so make the tenancy middleware on them refuse a host it does not know rather than carry on without a tenant, with a `404`. Most tenancy packages throw an exception for an unknown domain; render it as a `404` in your exception handler, so the refusal is an answer rather than a server error.

## Calls made outside HTTP

Inside an MCP request, the tenant the server's middleware identified stays set for the whole call, whatever the source: a command, job, action or model tool runs in it too, because nothing between the endpoint and the tool resets tenancy.

Outside HTTP there is no middleware to identify one: `mcp-bridge:call`, a stdio server, and a direct `ToolRunner` call such as the testing helpers make. For those, initialise the tenant in [`execution.middleware`](/reference/php-api#middleware-around-a-call), from the actor or from the call. A queued job tool runs in a worker that knows no tenant either; use your tenancy package's queue support, which records the tenant on a job dispatched inside one.

## A Filament panel with tenancy

Filament's own tenancy, the `->tenant()` of a panel, is a second thing to name: its scope filters a resource's records only once the panel's tenant is set, which a request to the panel does from its URL and a tool call cannot. The Filament source refuses such a panel unless its entry in `sources.filament.panel` says `'tenancy' => true`, which states that the key `ResolvesTenant::current()` answers with is the key of the panel's tenant model. Each call then runs inside that tenant, for a person its `canAccessTenant()` lets in, and is refused when the request belongs to none. Binding `ResolvesTenant` for this also turns the token binding below on. [A panel with tenancy](/sources/filament-panels#a-panel-with-tenancy) has the rules.

## The console knows no tenant

`mcp-bridge:token` and `mcp-bridge:call --as` look a user up through the default guard's provider, outside any tenant. By email that is ambiguous where two tenants have a user with the same address, and with a database per tenant it asks the central database. Pass the user's id, or run the command inside the tenant's context, the way your tenancy package runs a command for a tenant.

## Binding tokens to a tenant

Binding makes a token remember the tenant it was issued in, and the guard refuses it anywhere else. It is off until you bind `KayedSpace\McpBridge\Contracts\ResolvesTenant`, which answers with the current tenant's key:

```php
namespace App\Mcp;

use App\Models\Tenant;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;

final class CurrentTenant implements ResolvesTenant
{
    public function current(): int|string|null
    {
        // Null when the request identifies no tenant.
        return Tenant::current()?->getKey();
    }
}
```

```php
// AppServiceProvider::register()
$this->app->bind(\KayedSpace\McpBridge\Contracts\ResolvesTenant::class, \App\Mcp\CurrentTenant::class);
```

Then run `php artisan migrate`, which adds the nullable `binding` column to the tokens table. `mcp-bridge:doctor` reports the column missing while binding is on, since without it every token is refused.

With binding on:

- **A token is bound when it is issued.** `createMcpToken()`, the [token panel](/guide/panel), the [token API](/guide/panel#a-json-api-for-your-own-screen) and both [Filament](/guide/filament) pages bind it to the current tenant, never to a value from a form or a request body, so nobody chooses the tenant their token works in. On the console, where there is no tenant to ask, `mcp-bridge:token --binding=<key>` names it. A token issued where no tenant is current would never authenticate, so issuing it throws `KayedSpace\McpBridge\Exceptions\TokenCannotBeBound`, the panel and the Filament pages show that as an error, the token API answers `422` under `name`, and the command fails.
- **The guard compares before anything else.** It refuses a token whose binding differs from the current tenant, a token with no binding, and every token on a request that identifies no tenant. It does this before loading the owner and before marking the token used, so a token presented in the wrong tenant reaches no tenant's data and leaves no trace. Keys are compared as strings, so an integer key matches the stored one.
- **The wrong order becomes loud.** With tenancy after `auth:`, no tenant is known when the guard asks, so every token is refused, at its own tenant's address too, instead of crossing tenants quietly.
- **Turning it off does not turn the check off.** A token that has a binding is refused once nothing is bound to `ResolvesTenant`.
- **The all-tokens Filament page** shows an administrator only the current tenant's tokens. On a panel that serves no tenant it shows every token.
- **`mcp-bridge:tokens`** shows each token's binding.

### Tokens issued before binding

A token issued before binding was on has no binding, so it is refused once binding is on. Issue new tokens, or, where your users carry their tenant's key, backfill the existing ones once:

```php
use KayedSpace\McpBridge\Models\McpToken;

McpToken::query()->whereNull('binding')->with('tokenable')->eachById(function (McpToken $token): void {
    $tenant = $token->tokenable?->getAttribute('tenant_id');

    if ($tenant !== null) {
        $token->forceFill(['binding' => (string) $tenant])->save();
    }
});
```

Run it where no tenant is set, so the owner is found whichever tenant it belongs to. With a database per tenant, run it inside each tenant, binding to that tenant's key.

### What binding does not cover

- **It is checked once, when the guard authenticates the MCP request.** A route tool's sub-request is handed the user the guard already authenticated, without asking again. A tenant your application identifies only inside that sub-request, from the path of the route being called, is not compared with the token. Identify the tenant on the MCP endpoint itself.
- **It covers package tokens on the `mcp-bridge` guard.** A server on `auth:sanctum` gets no binding check, and a call over stdio or from `mcp-bridge:call` presents no token to compare: it runs without a tenant, binding or not, until [`execution.middleware`](#calls-made-outside-http) sets one.
- **Rate limits are keyed by the actor, not the tenant.** A limit counts the calls of an actor's class and id. With a database per tenant and one user model, ids repeat across tenants and two people share a count, so make the cache tenant aware, as most tenancy packages can, or give each tenant its own store. Confirmation handles, idempotency keys, staged files and the status of a queued job name the tenant `ResolvesTenant` answers with as well, so none passes from one tenant to another. That tenant is the one the request is in before the tool runs: for a [call made outside HTTP](#calls-made-outside-http), whose tenant `execution.middleware` sets, there is none yet, and a tenant aware cache is what keeps them apart.
- **The audit trail and the kill switch belong to no tenant.** `mcp-bridge:kill` switches a tool off for every tenant. The [activity page](/guide/filament#activity) reads the trail through the user model's own query, so a user model scoped to the tenant scopes the page with it; where users are shared across tenants and that query does not narrow them, override the page's `owners()` or `entriesQuery()`. The trail's `actor_id` is text, and the page casts the owner keys to match it in one subquery (`TEXT` on PostgreSQL and SQLite, `CHAR` on MySQL and MariaDB, `NVARCHAR(255)` on SQL Server). With the trail on its own [`database.connection`](/reference/configuration#database), the subquery cannot reach the users table, so the page reads the visible owners' keys first: one more query, and a list as long as the tenant's users.

## Testing it

`assertTokenRefusedAt()` sends a request to a server on a host and asserts the token is refused, through the server's own middleware, so it checks the order and the binding together:

```php
it('keeps a tenant token in its tenant', function () {
    // inTenant() stands for your tenancy's way of running code in a tenant.
    $token = inTenant($tenantA, fn () => $user->createMcpToken('Claude', ['courses:read'])->plainText);

    $this->assertTokenRefusedAt('b.example.test', $token)
        ->assertTokenRefusedAt('example.test', $token);
});
```

A `401`, `403` or `404` counts as refused; anything else, a `500` included, fails the test with the status the server gave. See the [testing reference](/reference/testing#assertions).
