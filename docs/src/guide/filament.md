# Filament

Three pages connect this package to a Filament panel: one where a signed-in user issues and revokes their own package tokens, one where an administrator manages everyone's, and one where they read what agents did. It needs Filament `^5.0`, which the package suggests rather than requires: `composer require filament/filament:"^5.0"` if your application does not have it.

## The tokens page

`mcp-bridge:token` issues a token for anyone, which is an operator's job. The panel page issues one for the person looking at it and only for them, because a token is the credential an agent acts with, and the person it acts as is the one who should hand it out and take it back.

Register the plugin in your panel provider:

```php
use KayedSpace\McpBridge\Filament\McpBridgePlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->plugin(McpBridgePlugin::make());
}
```

The page appears in the navigation as "MCP tokens" at `/mcp-tokens`. Who sees it is the [token panel's](/guide/panel) rule: the `viewMcpBridge` gate when you define one, and the local environment alone when you do not, so outside local the page is hidden and refused until you write the gate:

```php
Gate::define('viewMcpBridge', fn (User $user): bool => $user->is_staff);
```

It lists the signed-in user's tokens with their scopes, client, last use, expiry and revocation, and offers two actions:

- **Issue a token.** Name, scopes (a tag per scope, suggested from the scopes your tools declare; `*` holds every scope and an empty list holds nothing, which is where the field starts), the client it is for, and an expiry that defaults to ninety days. With [`tokens.max_lifetime`](/reference/configuration#tokens) set, the expiry is required and no later than the cap. The plain token is shown once, in a notification that stays until dismissed, with the name and address of each configured server under it: the server's `path` on the host the panel is served from, so the person handing it to an agent has both in one place. The address is always on the panel's host, so an application that serves MCP on another host shows an address its agents cannot use.
- **Revoke.** Marks the token revoked rather than deleting it, so the audit trail still has something to name. An agent connected with it stops at its next request, and [work it already queued stops too](/guide/security#identity-and-authority-outlive-dispatch).

The page needs the panel's user to be an Eloquent model, which is where the token is attached. It does not need `HasMcpTokens` on that model; the trait is what the guard and the scope check use when the token comes back.

An application without Filament gets the same page from the package's own [token panel](/guide/panel), and both can be on at once.

## Everyone's tokens

The second page, "All MCP tokens" at `/all-mcp-tokens`, is for administrators. It shows to whoever the `manageMcpTokens` gate allows, and in the local environment alone when you have not defined that gate:

```php
Gate::define('manageMcpTokens', fn (User $user): bool => $user->is_admin);
```

It lists every token whose owner the administrator can see, revokes any of them, and issues a token for someone else:

- **Person.** A search over the panel guard's user model, through its own query with its global scopes, so a user model scoped to a tenant offers only that tenant's people. It matches the email or name, and the key when the text is exactly one: a key is compared only with text that could be one, digits for an integer key, a UUID or ULID otherwise, so PostgreSQL is never asked to compare a word with a `uuid` column. At most fifty results. The model needs `HasMcpTokens`.
- **Level.** *View* grants the scopes only read-only tools ask for; a scope a change tool also asks for is left out, because granting it would open that tool too. *View and change* grants every scope a tool asks for. Each option lists the scopes it grants before you pick it. The scopes are fixed when the token is issued, so a tool added later with a new scope needs a new token. With [`GrantsMcpScopes`](/guide/security#scope-levels) bound, the level is narrowed to the scopes the person holds on the servers, since the gate would refuse the rest on every call; a level they hold none of is refused under the field. A server that answers `null` leaves the level as it is.
- Name, client and expiry, as on the first page, with the same `tokens.max_lifetime` cap.

The tokens listed are those whose owner the owner model's own query returns, global scopes included, and revoke finds its record among them, so an administrator cannot see or revoke the token of a person their scopes hide. A token whose owner was deleted no longer authenticates, and is not listed. With [token binding](/guide/multi-tenancy#binding-tokens-to-a-tenant) on, the page lists only the current tenant's tokens as well, and a token issued from either page is bound to the current tenant. A panel that serves no tenant lists every token and cannot issue one.

### Without issuing for others

A token issued here acts as the person picked, and the audit trail records its calls as theirs. To let administrators see and revoke tokens and issue none for someone else, say so on the plugin:

```php
->plugin(McpBridgePlugin::make()->issueForOthers(false))
```

The button is not registered at all, on `ManageMcpTokens` or a subclass of it. The first page still issues a person their own token, and `mcp-bridge:token` still issues anyone's from a shell.

### Narrowing the pages for your application

The pages' queries are protected methods, so an application subclasses a page and registers the subclass instead:

| Method | On | Default | Override it to |
| --- | --- | --- | --- |
| `tokensQuery(): Builder` | Both pages | The signed-in user's tokens; on the second page, every token whose owner the owner model's query returns, bound to the current tenant when tokens are | List, and so revoke, fewer tokens |
| `owners(): Builder` | All MCP tokens | The panel guard's user model, `query()`, with its global scopes | Search another model |
| `issuableTo(Builder $owners): Builder` | All MCP tokens | `$owners` unchanged | Issue only for some of them, such as people holding a role in the current team |

```php
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Filament\Pages\ManageMcpTokens;

class TeamMcpTokens extends ManageMcpTokens
{
    protected function issuableTo(Builder $owners): Builder
    {
        return $owners->whereHas('roles', fn (Builder $roles) => $roles->where('name', 'agent-user'));
    }
}
```

```php
use KayedSpace\McpBridge\Filament\Pages\McpTokens;

->plugin(McpBridgePlugin::make()->pages([McpTokens::class, TeamMcpTokens::class]))
```

`pages()` registers exactly the pages it is given, so an application can also register only `ManageMcpTokens`, or only the own-tokens page. Without it, every page is registered: `McpTokens`, `ManageMcpTokens` and `McpActivity`.

A level is made of scopes, so it can only hold back a tool that asks for one. A route tool that declares no scope is open to any token, *View* included, write routes among them; [`security.default_scopes`](/reference/configuration#security) gives every such tool a read or write scope so the levels cover them too. And whoever passes `manageMcpTokens` can mint a token that acts as any user, so grant that gate as you would grant impersonation, or [turn issuing for others off](#without-issuing-for-others). In a tenant panel the people offered are those the user model's own query returns: where users are shared across tenants and that query does not narrow them, whoever holds the gate in one tenant can issue a token, bound to that tenant, for a user of another, so narrow it with `issuableTo()`.

## OAuth connections

With `laravel/passport` installed, both pages show a second table under the tokens for OAuth connections. Each row shows the client's name, when it connected, its last call from the [audit trail](/guide/audit-and-events) and the [connection's expiry](/guide/panel#oauth-connections). A connection stays listed and revocable for as long as the client can use or renew it. The first page shows the signed-in person's own connections. The second shows connections for everyone the owner's query returns and identifies the person on each row.

**Revoke** marks all the client's access and refresh tokens for the selected account revoked, including any issued since the page loaded. A queued job the connection started stops too, as for a package token.

The query is a public method on each page, `connectionsQuery()`, narrowed in a subclass as `tokensQuery()` is. Without Passport the table is not there. A connection is someone's by the rule the [JSON API](/guide/panel#oauth-connections) uses, with the person taken from the panel's own sign-in: one bound to a server belongs to the people of that server's guard, and an unbound one is listed only where the application has one user table. A token whose user table cannot be told is listed for nobody. Only Eloquent user providers are matched. A front end of your own lists and revokes the same connections through that API.

## Activity

The third page, "MCP activity" at `/mcp-activity`, is the [audit trail](/guide/audit-and-events) for whoever the `manageMcpTokens` gate allows: who made each call, the tool, the outcome with its error code, the client and when, newest first, filtered by person and outcome and searched by tool. The person filter searches the people the page shows, by email, name or exact key, as the person field of everyone's tokens does. A call to a tool the caller cannot see is there too, as a refusal.

It shows the calls of everyone the owner model's own query returns, global scopes included, as the tokens page does, so a user model scoped to a tenant keeps another tenant's activity off it. People deleted with `SoftDeletes` are included, here and in the person filter, since what someone's agents did is asked most often once they have left; a person deleted for good is not, because nothing is left to say which tenant they were in. A call is matched to its person by the actor's class and key; the trail stores the key as text, so the page casts the owner keys in its query, which is what lets an integer or uuid key match on PostgreSQL. A call made as an actor of another class than the panel's user model is not shown. The trail holds no tenant of its own, so where users are shared across tenants and the user model's query does not narrow them, whoever holds `manageMcpTokens` in one tenant reads every tenant's calls: narrow the page in a subclass by overriding `owners()` or `entriesQuery()`, registered through `pages()`.

Nothing else is added to the panel: no resources. Read the rest of the trail from the database or through [`ToolCalled`](/guide/audit-and-events#the-event).

## Your resources as tools

The source can serve [several panels](/sources/filament#several-panels), with separate scopes, authority, rate limits, tool prefixes and groups in [each panel's entry](/sources/filament#a-panel-s-own-settings). A [panel with tenancy](/sources/filament#a-panel-with-tenancy) needs an explicit setting and the application's tenant resolver. A tool is listed and called only for someone its panel and tenant let in.

The plugin adds pages to a panel; the [Filament source](/sources/filament) goes the other way, and serves the panel's own resources to agents. Each resource you list under `sources.filament.resources` becomes a list tool and a get tool on `/mcp/ops`, answering with what the resource's table and infolist show, through its own query and policies, as the token's owner would see it in the panel. Each action you list under `sources.filament.actions` becomes a tool that runs it as its modal would, and with [`sources.filament.files`](/sources/filament#files) its file fields take files too. The source does not need the plugin, and a resource or action is exposed only with the scopes and abilities its entry declares. A panel that decides access in its resources rather than its policies can [take the authority from the resource](/sources/filament#authority-from-the-resource); a form that sets a password is [refused](/sources/filament#secret-fields) until its entry accepts the field; and a field whose choices follow earlier answers is answered through [`options_for`](/sources/filament#choices-worked-out-from-earlier-answers).
