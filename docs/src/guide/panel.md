# The token panel

A small panel, served by the package, where a signed-in user issues and revokes their own tokens and sees what agents did with them. It needs no Filament and no asset build: a few routes and Blade views, styled on their own, in light and dark.

<img class="screenshot light-only" src="/screenshots/panel-tokens-light.png" alt="The tokens page: four usage figures, then each token with its scopes, expiry, calls and refusals in the last seven days, and a Revoke button.">
<img class="screenshot dark-only" src="/screenshots/panel-tokens-dark.png" alt="The tokens page: four usage figures, then each token with its scopes, expiry, calls and refusals in the last seven days, and a Revoke button.">


`mcp-bridge:token` issues a token for anyone, which is an operator's job. The panel issues one for the person looking at it and only for them, because a token is the credential an agent acts with, and the person it acts as is the one who should hand it out and take it back.

## Reaching it

The page is at `/mcp-bridge` by default, set by `panel.path`. Who may open it:

- In the `local` environment, anyone signed in.
- Anywhere else, only when the application defines a `viewMcpBridge` gate and it allows the user. Until the gate exists, production answers `403` to everyone.
- Once the gate is defined it decides in every environment, local included.

Define the gate in a service provider's `boot` method:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('viewMcpBridge', fn (User $user): bool => $user->isAdmin());
```

A guest is refused even when the gate would allow one, because a token belongs to someone and the panel issues it for the person signed in.

### Middleware and guard

`panel.middleware` is `['web', Authorize::class]`: the session stack and the gate check above. To take the user from a guard other than the default, add its `auth` middleware before the check:

```php
'panel' => [
    'middleware' => ['web', 'auth:practitioner', \KayedSpace\McpBridge\Http\Middleware\Authorize::class],
],
```

### Switching it off

`panel.enabled` to `false`, or `MCP_BRIDGE_PANEL=false`, makes the routes answer `404`. The switch is read on each request, so it holds with a cached route table.

## Tokens

The tokens page lists the user's tokens with their scopes, client and expiry. Beside each are the calls and refusals it made in the last seven days and the time of its last use, read from the audit trail. Four figures at the top cover every call made as the user, whatever it came with: a package token, a Sanctum token, another guard or a session. They show active tokens, calls, refusals and the last call. The list is paginated, ten tokens to a page.

### Issuing a token

**Issue a token** opens a dialog with five fields:

| Field | What it sets |
| --- | --- |
| Name | What the token is for, so it can be told apart later |
| Scopes | One checkbox per scope a tool on the manifest declares, plus `*` for every scope. Nothing ticked is a token that holds nothing |
| Other scopes | Scopes no tool declares yet, comma separated |
| Client | Which agent the token is for, recorded in the audit trail |
| Expires in days | Defaults to `tokens.default_expiry`. Empty means the token never expires, unless [`tokens.max_lifetime`](/reference/configuration#tokens) is set, which makes it required and caps it |

<img class="screenshot light-only" src="/screenshots/panel-issue-light.png" alt="The issue dialog: name, scope checkboxes, other scopes, client and expiry in days.">
<img class="screenshot dark-only" src="/screenshots/panel-issue-dark.png" alt="The issue dialog: name, scope checkboxes, other scopes, client and expiry in days.">

The plain token is shown once, on the page after the redirect, and only its hash is stored. Under it is the address of every configured server on this host, so the person knows where to paste it.

With [token binding](/guide/multi-tenancy#binding-tokens-to-a-tenant) on, the token is bound to the current tenant; there is no field for it. Where no tenant is current, the dialog refuses with an error under the name.

### Revoking a token

**Revoke** marks a token revoked rather than deleting it, so the audit trail can still name it. An agent connected with it stops at its next request, and [work it already queued stops too](/guide/security#identity-and-authority-outlive-dispatch). A token that belongs to someone else is not found.

## Activity

The activity page is the audit trail scoped to the signed-in user: every call an agent made as them, or with one of their tokens, newest first. Each call shows the tool, the outcome and its code, the credential it came with (a package token by its name, or another kind of token), the client, the duration and the redacted arguments, which open underneath. The list is paginated, 25 calls to a page.

<img class="screenshot light-only" src="/screenshots/panel-activity-light.png" alt="The activity page: filters for token, outcome and tool, then a table of calls with their outcome, client, duration and arguments.">
<img class="screenshot dark-only" src="/screenshots/panel-activity-dark.png" alt="The activity page: filters for token, outcome and tool, then a table of calls with their outcome, client, duration and arguments.">

It filters by token, outcome and exact tool name. A token filter naming someone else's token is ignored. The page and the usage figures need `audit.driver` set to `database`; with another driver both are empty.

## Theme

The panel follows the system theme or a choice kept in the browser, and starts in dark. The switch is in the header.

## Language and direction

Every word on the panel and on the [Filament pages](/guide/filament) comes from the package's translation files, in the application's locale. English and Arabic ship; the Arabic catalog lays the panel out right to left. To translate them into another language, or to change the English, publish the files to `lang/vendor/mcp-bridge` and add a folder per locale:

```bash
php artisan vendor:publish --tag=mcp-bridge-translations
```

The panel's `lang` follows the locale and its `dir` comes from the `direction` line of `panel.php`, so a locale that sets it to `rtl` lays the panel out right to left. The Filament pages follow Filament's own direction.

## Users without the trait

A user model without `HasMcpTokens` still sees its tokens and activity. It is told why it cannot issue one, and is refused if it tries, the way `mcp-bridge:token` refuses.

The panel's user must be an Eloquent model, because that is where the token is attached. The trait is what the guard and the scope check use when the token comes back.

## A JSON API for your own screen

An application with its own front end, a single-page app for instance, can draw the token screen itself from six JSON endpoints. They answer for the signed-in user only, and ask the same `viewMcpBridge` rule as the page.

They are off until you switch them on:

```php
// config/mcp-bridge.php
'api' => [
    'enabled' => true,                             // or MCP_BRIDGE_API=true
    'prefix' => 'mcp-bridge/api',
    'middleware' => ['api', 'auth:sanctum'],
    'issue' => true,
],
```

Set `api.issue` to `false` when people should not issue their own tokens, because a manager or an operator hands them out. They still list and revoke theirs; the issue call answers `403`, and `meta.issue` in the token list is `false`, so the front end can leave its issue button out.

`api.middleware` is yours to set: the stack and the guard your front end signs in on. `auth:sanctum` suits a first-party SPA on Sanctum. The API is a person's own screen, so it answers a session, and a token only when the token was issued for it: an MCP token is always refused, and a Sanctum or Passport token must carry the `mcp-bridge:tokens` ability or scope (or `*`). Otherwise a token issued for `orders:read` could mint one that reaches everything. The routes are registered at boot, and only when `api.enabled` is `true`, so with a cached route table run `php artisan route:cache` after turning them on or off.

| Method | Path | Name | Answers |
| --- | --- | --- | --- |
| `GET` | `/mcp-bridge/api/tokens` | `mcp-bridge.api.tokens.index` | The user's tokens under `data`, newest first; under `meta.scopes` the scopes a tool on the manifest declares, and under `meta.issue` whether the user may issue one |
| `POST` | `/mcp-bridge/api/tokens` | `mcp-bridge.api.tokens.store` | `201` with the new token under `data`, its plain text under `plain_text`, and each server's address under `servers` |
| `DELETE` | `/mcp-bridge/api/tokens/{token}` | `mcp-bridge.api.tokens.destroy` | Revokes one of the user's tokens and returns it under `data` |
| `GET` | `/mcp-bridge/api/connections` | `mcp-bridge.api.connections.index` | The user's live OAuth connections under `data`, newest first; empty without Passport |
| `DELETE` | `/mcp-bridge/api/connections/{connection}` | `mcp-bridge.api.connections.destroy` | Revokes one of the user's connections with its refresh token, and returns it under `data` |
| `GET` | `/mcp-bridge/api/activity` | `mcp-bridge.api.activity` | The calls made as the user, newest first, 25 to a page, as Laravel's paginator JSON; `?page=2` for the next |

Every response gives a token the same fields, the ones the page shows: `id`, `name`, `scopes`, `client`, `usable` (neither revoked nor expired), `last_used_at`, `expires_at`, `revoked_at` and `created_at`. Its hash and its owner are never in the JSON. An activity row has `id`, `tool`, `outcome`, `error_code`, `credential`, `token_id`, `client`, `duration_ms`, the redacted `arguments` and `created_at`. `token_id` is set for a call made with a package token, and is that token's `id` in the list; for any other credential it is `null`. What your application adds to the audit context stays in the trail.

Each answer is built from an API resource, `McpTokenResource`, `McpConnectionResource` and `McpActivityResource` under `KayedSpace\McpBridge\Http\Resources`, so an OpenAPI generator such as [Scramble](https://scramble.dedoc.co) describes the fields when the API's prefix is one it documents. Both lists declare their resource, the tokens list its `meta` (`scopes` as an array of strings, `issue` as a boolean), and every field its type, in the classes' own PHPDoc. A generator reads a package under `vendor` by what it declares and never by its method bodies, so the description is the same there: Scramble `0.13.50` and newer export each list's `data` as an array of its resource.

### Issuing through the API

The body takes the dialog's fields, without the one for other scopes:

```json
{
    "name": "Claude",
    "scopes": ["courses:read"],
    "client": "claude-code",
    "expires_in_days": 30
}
```

Each scope must be `*` or one of `meta.scopes`. A front end offers what that list holds, so anything else is a typo or a scope no tool checks, and is refused. `expires_in_days` left out means the token never expires, unless `tokens.max_lifetime` is set, which makes it required and caps it, as in the dialog.

The response is the only place the plain token appears; it cannot be asked for again:

```json
{
    "data": {
        "id": 7,
        "name": "Claude",
        "scopes": ["courses:read"],
        "client": "claude-code",
        "usable": true,
        "last_used_at": null,
        "expires_at": "2027-01-13T10:00:00.000000Z",
        "revoked_at": null,
        "created_at": "2026-12-14T10:00:00.000000Z"
    },
    "plain_text": "mcpb_...",
    "servers": [
        { "key": "default", "name": "Acme API", "url": "https://acme.test/mcp" },
        { "key": "ops", "name": "Acme Operations", "url": "https://acme.test/mcp/ops" }
    ]
}
```

`servers` lists every configured server with a path, its address on the host the request came to, so the front end can show where the token goes.

Errors are Laravel's `422` validation JSON, each under the field it concerns, for a request sent with `Accept: application/json`. A user model without `HasMcpTokens`, and a token with no tenant to bind to, are refused under `name`, as in the dialog.

### OAuth connections

With [OAuth through Passport](/guide/users-agents#oauth-with-passport), an agent the person connected holds a Passport access token rather than a package token. The connections endpoints list and revoke those, as the [Filament pages](/guide/filament#oauth-connections) do. A connection has `id`, `client` (the client's name), `scopes`, `server` (the server it is [bound to](/guide/users-agents#a-sign-in-per-server), or `null`), `last_used_at` (its last call in the audit trail), `expires_at` (when its access token expires), `connection_expires_at` and `created_at`. Revoking a listed id revokes the client's access and refresh tokens for that account, including any replacement issued after the list was fetched.

A connection is listed while its access token is unrevoked and either unexpired or holding an unrevoked, unexpired refresh token. With short access tokens, such as `Passport::tokensExpireIn(now()->addDay())` beside long refresh tokens, a client idle for longer than a day can still renew, so it stays listed and revocable and its `expires_at` is in the past. A refresh replaces the access token and revokes the one before it, so a connection is listed once, under a new `id`.

`connection_expires_at` is the latest usable refresh token expiry for the client and account. It falls back to the latest access token expiry when the client cannot renew. An open-ended connection or a revoked connection in a revoke response has `null` there.

Passport stores only the user id, and two user tables can share one, so a connection is read as the person's only from what is stored and configured. The signed-in person is matched by their model's exact class and table against every user provider, the ones `auth.providers` lists and the ones a guard names; a model that extends another, on a table of its own, is not the other.

- A token [bound to a server](/guide/users-agents#a-sign-in-per-server) is the person's when its user id is theirs and the provider of that server's `oauth.guard` reads their class and table.
- An unbound token is the person's when its user id is theirs, only where every user provider reads the same class and table. With more than one user table it is listed for nobody and nobody can revoke it here, whatever its client names: a client's `provider` does not say who approved through it. Revoke those through Passport in your own code.

Someone no user provider reads sees an empty list. A token bound to a server no longer configured is listed for nobody. Only Eloquent user providers are matched, and one that is not Eloquent, or whose model cannot be built outside the context it needs, counts as another user table.

### Someone else's token

Every endpoint asks `KayedSpace\McpBridge\Policies\McpTokenPolicy`, which the `McpToken` model names with `#[UsePolicy]`. `viewAny` and `create` ask the panel's rule above, and `create` is refused for everyone under `api.issue = false`. `delete` also asks that the token is the user's own, so someone else's token answers `403`, where the page answers `404`; `revokeConnection` does the same for an OAuth connection. A token or a connection that does not exist answers `404`. Register your own policy for `McpToken` with `Gate::policy()` to decide differently.

The controllers carry [`#[McpIgnore]`](/reference/attributes#mcpignore), so the endpoints never become tools, whatever the [mode](/guide/security#routes-follow-the-mode) and prefix: an agent holding a narrow token cannot call them to mint itself a wider one.

## Filament instead, or as well

An application with Filament gets the same page inside its panel from the [Filament plugin](/guide/filament). Both can be on at once; they read and write the same table.
