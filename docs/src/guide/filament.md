# Filament

Two pages connect this package to a Filament panel: one where a signed-in user issues and revokes their own package tokens, and one where an administrator manages everyone's. It needs Filament `^5.0`, which the package suggests rather than requires: `composer require filament/filament:"^5.0"` if your application does not have it.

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

- **Issue a token.** Name, scopes (a tag per scope, suggested from the scopes your tools declare; `*` holds every scope and an empty list holds nothing, which is where the field starts), the client it is for, and an expiry that defaults to ninety days. With [`tokens.max_lifetime`](/reference/configuration#tokens) set, the expiry is required and no later than the cap. The plain token is shown once, in a notification that stays until dismissed.
- **Revoke.** Marks the token revoked rather than deleting it, so the audit trail still has something to name. An agent connected with it stops at its next request, and [work it already queued stops too](/guide/security#identity-and-authority-outlive-dispatch).

The page needs the panel's user to be an Eloquent model, which is where the token is attached. It does not need `HasMcpTokens` on that model; the trait is what the guard and the scope check use when the token comes back.

An application without Filament gets the same page from the package's own [token panel](/guide/panel), and both can be on at once.

## Everyone's tokens

The second page, "All MCP tokens" at `/all-mcp-tokens`, is for administrators. It shows to whoever the `manageMcpTokens` gate allows, and in the local environment alone when you have not defined that gate:

```php
Gate::define('manageMcpTokens', fn (User $user): bool => $user->is_admin);
```

It lists every token with its owner, revokes any of them, and issues a token for someone else:

- **User.** Their id or email, looked up through the panel guard's user provider the way `mcp-bridge:token` looks one up. The model needs `HasMcpTokens`.
- **Level.** *View* grants the scopes only read-only tools ask for; a scope a change tool also asks for is left out, because granting it would open that tool too. *View and change* grants every scope a tool asks for. Each option lists the scopes it grants before you pick it. The scopes are fixed when the token is issued, so a tool added later with a new scope needs a new token.
- Name, client and expiry, as on the first page, with the same `tokens.max_lifetime` cap.

With [token binding](/guide/multi-tenancy#binding-tokens-to-a-tenant) on, the page lists only the current tenant's tokens, and a token issued from either page is bound to the current tenant. A panel that serves no tenant lists every token and cannot issue one.

A level is made of scopes, so it can only hold back a tool that asks for one. A route tool that declares no scope is open to any token, *View* included, write routes among them; [`security.default_scopes`](/reference/configuration#security) gives every such tool a read or write scope so the levels cover them too. And whoever passes `manageMcpTokens` can mint a token that acts as any user, so grant that gate as you would grant impersonation. In a tenant panel the list shows the current tenant's tokens, but the user is looked up through the panel guard's provider, outside any tenant: where users are shared across tenants, whoever holds the gate in one tenant can issue a token, bound to that tenant, for a user of another.

Nothing else is added to the panel: no resources, no widgets and no call log. Read the audit trail from the database or through [`ToolCalled`](/guide/audit-and-events#the-event).

## Your resources as tools

The plugin adds pages to a panel; the [Filament source](/sources/filament) goes the other way, and serves the panel's own resources to agents. Each resource you list under `sources.filament.resources` becomes a list tool and a get tool on `/mcp/ops`, answering with what the resource's table and infolist show, through its own query and policies, as the token's owner would see it in the panel. Each action you list under `sources.filament.actions` becomes a tool that runs it as its modal would. The source does not need the plugin, and a resource or action is exposed only with the scopes and abilities its entry declares.
