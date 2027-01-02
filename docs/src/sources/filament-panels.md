# Filament panels

Declare a whole panel at once, serve several panels from one application, and serve a panel with tenancy. All of it is configuration: a panel has no class of its own to carry an attribute. What one resource, list or action needs beside it goes [on the resource](/sources/filament#settings-of-a-resource).

## Serve the whole panel

With `expose` set to `all`, every resource of the panel is served, with every list of related records and every action its pages offer. Name one scope for reads and one for changes:

```php
// config/mcp-bridge.php
'filament' => [
    'enabled' => true,
    'panel' => 'admin',
    'expose' => 'all',
    'scopes' => ['read' => 'panel:read', 'write' => 'panel:write'],
],
```

Then take out, or tighten, what should differ:

::: code-group

```php [On the resource]
#[McpIgnore]
class AuditLogResource extends Resource {}

#[McpOutput(withhold: ['customer.address'])]
#[McpAction('edit:delete', exclude: true)]
#[McpAction('edit:refund', scopes: ['orders:refund'], abilities: ['refund-orders'])]
class OrderResource extends Resource {}
```

```php [In configuration]
'resources' => [
    AuditLogResource::class => ['exclude' => true],
    OrderResource::class => ['withhold' => ['customer.address']],
],
'actions' => [
    OrderResource::class => [
        'edit:delete' => ['exclude' => true],
        'edit:refund' => ['scopes' => ['orders:refund'], 'abilities' => ['refund-orders']],
    ],
],
```

:::

Each tool with no authority of its own takes this one:

| Tool | Scope | Ability |
| --- | --- | --- |
| `list`, `get` | `scopes.read` | `viewAny,<Model>`, the model policy's `viewAny` |
| A list of related records | `scopes.read` | `viewAny,<Model>` and `viewAny,<Related>`: both policies let the person in |
| A create: `create:create`, or a list page's `create` | `scopes.write` | `create,<Model>` |
| Any other action | `scopes.write` | `viewAny,<Model>` |
| Any tool of a [nested resource](/sources/filament-related-records#nested-resources) | As above | The one above, and `viewAny,<Parent>` for each parent |

That decides who sees the tool. Every call then asks what the page and the action ask. A token holding only the read scope sees no action.

A tool is refused when the scope for its kind is unset or the policy has no method for its ability. Write the method, or give the entry its own abilities. `mcp-bridge:lint` reports an unset scope as `MCP_BRIDGE_LINT_FILAMENT_SCOPE`, and what `all` found and could not serve as a warning or a note: `mcp-bridge:lint --all` shows both. Any value of `expose` but `all` is `listed`.

### What is found

- **Lists of related records**: the table of each relation manager on the view and edit pages, groups included, and of each page that manages related records. One shown on both pages is served from the view page, which more people may open.
- **Actions**: the header actions of the list, edit and view pages, the record actions of the table, the create and edit pages' forms, and the header and record actions of each relation manager and related page. Actions in a group count.
- **Not found**: bulk actions, an action placed inside a schema, such as a section's header, and one that `headerActions()` or `recordActions()` returns only for some records. Return it always, and decide with its own `visible()`, which is asked on every call.

### How tools are told apart

- **An action on more than one page** is served once, from the first page that can run it: edit, view, create, table, the list page's header, then a related page.
- **Two resources over one model**, such as `OrderResource` and `LedgerResource` over `Order`, are named by the resource: `filament_list_orders` and `filament_list_ledgers`.
- **What somebody declared** is served as declared, before anything `all` found.
- **Excluding a resource** switches off its list, its get, and the related lists and actions found on it, those of a relation manager whose related resource it is included. An action declared with its own settings is still served. **Excluding an action or a related list** does not hand its name to the same one on another page.

### Authority from the resource

Many panels decide who may open a resource in the resource, with `canAccess()`, `canViewAny()`, `canCreate()` or `getAuthorizationResponse()`, and keep the model policy for other callers. Set `authority` to `resource` and the tools ask the resource instead of the policy:

```php
'filament' => [
    'expose' => 'all',
    'authority' => 'resource',
    'scopes' => ['read' => 'panel:read', 'write' => 'panel:write'],
],
```

| Tool | Ability |
| --- | --- |
| Any but a create | `mcp-bridge.canAccess,<Resource>`: the person enters the panel, and `Resource::canAccess()` lets them in |
| A create | `mcp-bridge.canCreate,<Resource>`: the same, and `Resource::canCreate()` |

Each is asked as the person, inside the panel, as Filament asks it on a page. A resource that throws while it is asked hides the tool, and the exception is reported.

**A resource with no answer of its own is refused**: one that overrides none of those methods, and skips authorization or has no policy method for the operation. Filament lets everyone who enters the panel into such a resource, which is not an authority. Write one of the methods, or give the entry its own abilities.

A list of related records needs an answer for those records too:

1. `canViewForRecord()` on the relation manager, or `canAccess()` on the related page;
2. or else the related resource's own answer;
3. or, without a related resource, `viewAny` in the related model's policy.

A relation manager that skips authorization asks neither of the last two, so it needs the first. An entry's own `abilities` always win. Any value but `resource` is `policy`.

## Several panels

`panel` takes one id or a list of them. Only a panel you name is served:

```php
'filament' => [
    'enabled' => true,
    'panel' => ['admin', 'support'],
    'expose' => 'all',
    'scopes' => ['read' => 'panel:read', 'write' => 'panel:write'],
],
```

| Question | Answer |
| --- | --- |
| Which panel is a resource read through? | Each panel of the list that registers it, with tools of its own for each. An entry's `panel` names one or several, and serves the resource through those only |
| What are its tools named? | Through the first panel, as with one panel: `filament_list_orders`. Through a later one, with that panel's id: `filament_list_support_orders`, `filament_refund_support_order`. So keep the panel whose names clients already use first. Two names that still meet are a [collision](/concepts/naming#collisions), which a [`prefix`](#settings-of-one-panel) solves |
| Whose guard, and whose door? | The tool's own panel's: its guard, its `canAccessPanel()`, its email verification. They are asked when tools are listed and on every call |
| Which scope? | `scopes.read` and `scopes.write` for every panel in the list, so a token holding `panel:read` reads every panel its owner may enter. A [panel's own entry](#settings-of-one-panel) gives it scopes of its own |
| What is an empty list? | No panel, so every resource is refused. Only `null` means Filament's default panel |
| What is a tool's id? | `filament:<Resource>:<operation>`, and `filament:<Resource>@<panel>:<operation>` through each further panel |

`mcp-bridge:doctor` names a panel in the list that is not registered.

## Settings of one panel

Key a panel's id to what differs for it. What its entry leaves out is what `sources.filament` says:

```php
'filament' => [
    'enabled' => true,
    'panel' => [
        'admin',
        'support' => [
            'expose' => 'all',
            'authority' => 'resource',
            'scopes' => ['read' => 'support:read', 'write' => 'support:write'],
            'rate_limit' => ['read' => '60/minute', 'write' => '10/minute'],
            'prefix' => 'desk',
            'group' => 'support',
        ],
    ],
],
```

Here the admin panel serves only what you declare, and the support panel everything it shows, as `filament_list_desk_orders`.

| Key | Effect |
| --- | --- |
| `expose` | `all` or `listed` for this panel. A typo is `listed`, and never serves more |
| `authority` | `resource` or `policy` for this panel |
| `scopes` | `read` and `write` for its tools under `expose = all`. A kind left out is the source's |
| `rate_limit` | One limit, or one for `read` and one for `write`. A tool's own entry or `#[McpRateLimit]` beats it. Anything else refuses the panel's tools |
| `confirm_changes` | [Every change asks first](/sources/filament-actions#every-change-asks-first), for this panel |
| `files` | [File fields](/sources/filament-forms#files) take files, for this panel |
| `read_forms` | Agents may [read what a form holds](/sources/filament-forms#read-a-form), for this panel |
| `prefix` | The word its tool names carry. An empty string names them bare. Unset, it is the panel's id for every panel after the first |
| `group` | A group or a list of them, beside what a resource declares with `#[McpGroup]`. A server whose `groups` names it [serves the panel](/guide/servers-and-modules#where-a-tool-lands) |
| `tenancy` | `true` serves [a panel with tenancy](#a-panel-with-tenancy). Read from the panel's own entry only |

## A panel with tenancy

Such a panel is refused unless its entry says `tenancy` and the application binds [`ResolvesTenant`](/guide/multi-tenancy#binding-tokens-to-a-tenant):

```php
'panel' => ['app' => ['tenancy' => true]],
```

The setting states that the key `ResolvesTenant::current()` answers is the key of this panel's tenant model. Every call then runs inside that tenant: Filament's own scope filters its resources, and a record a call creates is given it.

::: warning
Binding `ResolvesTenant` also turns [token binding](/guide/multi-tenancy#binding-tokens-to-a-tenant) on for the whole application. A package token issued without a tenant is refused from then on: see [tokens issued before binding](/guide/multi-tenancy#tokens-issued-before-binding).
:::

| Rule | Why |
| --- | --- |
| The tenant is never an input | An agent that could name one could read another tenant's records. It is the one the request belongs to. A package token on the `mcp-bridge` guard is bound to it; an OAuth or Sanctum token is bound to nothing, and the third rule is what keeps its owner out of other tenants |
| The tenant is found by its key | The slug a panel URL carries is never read |
| The person must belong to it | The user model implements Filament's `HasTenants`, and its `canAccessTenant()` is asked when tools are listed and on every call |
| Every way of not knowing refuses | No tenant for the request, a key no tenant has, or a user who is not `HasTenants`: no tool is listed, and a call is refused. Filament's scope filters nothing while no tenant is set, so nothing runs without one |
| A panel that requires a tenant subscription is refused | Its billing middleware does not run for a tool call |

A resource with `$isScopedToTenant = false` is read across tenants, as the panel reads it. The panel's `tenantMiddleware()` does not run: what it starts for a request belongs in the middleware of the MCP server's route.

### When the tenant must be known

| The tool is authorised by | The tenant must be set before |
| --- | --- |
| The resource, with `authority = resource` | The gate, which comes before [`execution.middleware`](/reference/php-api#middleware-around-a-call). A call outside HTTP, such as `mcp-bridge:call`, has to start inside the tenant's context |
| A model policy, or an entry's own abilities | The tool runs, after that middleware. The gate asks the ability outside the panel, where `Filament::getTenant()` is `null` |

Listing asks the door of every tool, so a list made where no tenant is known shows none of this panel's.

## Compiling with nobody signed in

The manifest compiles at `optimize` and `mcp-bridge:cache`, with nobody signed in and no tenant. A `table()`, `infolist()`, tab or form that reads settings or the database finds nothing there. Every resource is read inside [`schema.context`](/concepts/schema#rules-that-need-request-state), the class where an application starts what its rules need, such as a stand-in tenant.

A resource that still throws is refused with the exception's message, as `cannot be read without a request: ...`, and every other tool compiles. One resource never fails the build.
