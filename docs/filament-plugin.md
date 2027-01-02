# MCP Bridge for Filament

MCP Bridge serves your Filament panel to AI agents over the [Model Context Protocol](https://modelcontextprotocol.io). Each resource becomes two read tools, a list and a get, and each action you choose becomes a tool that runs it as its modal or page would. An agent gets what the same person would see in the panel: the resource's own query, its policies and the panel's own guard decide every call.

The plugin also adds three pages to your panel: one where a person issues and revokes their own agent tokens, one where an administrator manages everyone's, and one that shows what agents did.

It is part of [Laravel MCP Bridge](https://laravel-mcp-bridge.kayed.dev), built on the official [`laravel/mcp`](https://github.com/laravel/mcp) package. This page covers everything a Filament application needs. [The rest of the package](#the-rest-of-the-package) lists what else it can serve.

## Documentation

The full documentation is available at [laravel-mcp-bridge.kayed.dev](https://laravel-mcp-bridge.kayed.dev).

## Version compatibility

| MCP Bridge | Filament | Laravel | PHP |
| --- | --- | --- | --- |
| 0.2.x | 5.x, tested from 5.12.4 | 12.41.1 or later, 13.x | 8.3 or later |

## Installation

Install the package and run its installer, which publishes `config/mcp-bridge.php` and runs the migrations:

```bash
composer require kayedspace/laravel-mcp-bridge
php artisan mcp-bridge:install
```

Add the token trait to the model your panel signs in:

```php
use KayedSpace\McpBridge\Concerns\HasMcpTokens;

class User extends Authenticatable
{
    use HasMcpTokens;
}
```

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

The pages use Filament's own components, so there is no theme step and nothing to compile.

## Serving resources

Switch the Filament source on and name the panel:

```php
// config/mcp-bridge.php
'sources' => [
    'filament' => ['enabled' => true, 'panel' => 'admin'],
],
```

Then declare a resource on its class, with the scope a token must hold and the ability its owner must pass:

```php
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool]
#[McpScope('tickets:read')]
#[McpAbility('view-tickets')]
#[McpOutput(withhold: ['customer.address'])]
class TicketResource extends Resource
{
    // ...
}
```

```php
Gate::define('view-tickets', fn (User $user): bool => $user->is_staff);
```

Or declare it in configuration, which changes no class:

```php
'filament' => [
    'enabled' => true,
    'panel' => 'admin',
    'resources' => [
        App\Filament\Resources\TicketResource::class => [
            'scopes' => ['tickets:read'],
            'abilities' => ['view-tickets'],
            'withhold' => ['customer.address'],
        ],
    ],
],
```

The agent now has two tools, both read-only:

| Tool | Reads | Fields | Asks |
| --- | --- | --- | --- |
| `filament_list_tickets` | The list page's table query, with its scopes, a page at a time. It takes the table's `search`, `sort`, `tab` and `filter`, and `fields` to choose columns | The table's columns | `Resource::canViewAny()` |
| `filament_get_ticket` | One record, found as its own page finds it | The infolist's entries, or the table's columns | `Resource::canView($record)` |

- **Values are the stored ones**, not what a column renders.
- **A `hidden()` or `visible()` closure is asked on every call**, as the person calling, so an agent gets a field only where that person sees it.
- **Left out**: a column hidden from everyone, one a closure computes, an image, and what the model's `$hidden` names.
- **`withhold`** keeps any other field from agents.

### The whole panel

To serve every resource, every list of related records and every action the panel offers, set `expose` to `all` and name one scope for reads and one for changes:

```php
'filament' => [
    'enabled' => true,
    'expose' => 'all',
    'scopes' => ['read' => 'panel:read', 'write' => 'panel:write'],
    'resources' => [
        App\Filament\Resources\AuditLogResource::class => ['exclude' => true],
    ],
],
```

Each tool then asks the model's policy (`viewAny`, or `create` for a create), and a list of related records asks the related model's too. A panel that decides access in `canAccess()` or `canViewAny()` on the resource sets `'authority' => 'resource'` and the tools ask the resource instead. A token holding only the read scope sees no action.

### Several panels

`panel` takes one panel id or a list of them, so one application serves its admin panel and its support panel together:

```php
'filament' => [
    'enabled' => true,
    'panel' => ['admin', 'support'],
    'expose' => 'all',
    'scopes' => ['read' => 'panel:read', 'write' => 'panel:write'],
],
```

Only a panel you name is served. A resource is served through each panel of the list that registers it, and each call runs inside its own panel, with its guard and its `canAccessPanel()`, so a person sees only the tools of the panels that let them in. Tools of the first panel keep their names. Tools of a later panel carry its id, such as `filament_list_support_orders`, so two panels that each show orders both get their tools.

A panel can have settings of its own, written as its id keyed to an array:

```php
'panel' => [
    'admin',
    'support' => [
        'expose' => 'all',
        'authority' => 'resource',
        'scopes' => ['read' => 'support:read', 'write' => 'support:write'],
        'prefix' => 'desk',
    ],
],
```

Here the support panel serves everything it shows, as `filament_list_desk_orders`, and the admin panel only what you declare. A panel's entry also takes `rate_limit`, `files`, `read_forms`, `confirm_changes` and a `group`.

### A panel with tenancy

A panel with tenancy is served when its entry says `'tenancy' => true` and your application binds the package's `ResolvesTenant` contract, which answers with the key of the tenant the request belongs to and also binds each package token to the tenant it was issued in. Each call then runs inside that tenant, for a person whose `canAccessTenant()` lets them in, with Filament's own scope filtering every record. An agent never names the tenant, and a call with no tenant is refused. [Serving a panel with tenancy](https://laravel-mcp-bridge.kayed.dev/sources/filament-panels#a-panel-with-tenancy) has the rules.

## Serving related records

The table of a relation manager, or of a page that extends `ManageRelatedRecords`, is a read tool of its own. Declare it on that class:

```php
#[McpTool]
#[McpScope('orders:read')]
#[McpAbility('view-orders')]
class NotesRelationManager extends RelationManager
{
    // ...
}
```

Or in configuration, by page and relationship:

```php
'relations' => [
    App\Filament\Resources\OrderResource::class => [
        'view:notes' => ['scopes' => ['orders:read'], 'abilities' => ['view-orders']],
        'payments:table' => ['scopes' => ['payments:read'], 'abilities' => ['view-payments']],
    ],
],
```

The agent now has `filament_list_order_related_notes`. It takes the order's key and what the table offers a person, and answers that order's notes alone, to someone who may open the page and whom `canViewForRecord()` lets in. [Related records](https://laravel-mcp-bridge.kayed.dev/sources/filament-related-records) has the rules.

## Serving actions

A button, a create page or an edit page becomes a tool that changes something. Declare each on the resource class, keyed by where a person clicks, or on the page or relation manager that has the button, as `#[McpAction('refund', ...)]`:

```php
use KayedSpace\McpBridge\Attributes\McpAction;

#[McpAction('edit:refund', scopes: ['orders:write'], abilities: ['refund-orders'], confirm: true)]
#[McpAction('create:create', scopes: ['orders:write'], abilities: ['create-orders'])]
class OrderResource extends Resource
{
    // ...
}
```

Or in configuration:

```php
'actions' => [
    App\Filament\Resources\OrderResource::class => [
        'edit:refund' => ['scopes' => ['orders:write'], 'abilities' => ['refund-orders'], 'confirm' => true],
        'create:create' => ['scopes' => ['orders:write'], 'abilities' => ['create-orders']],
    ],
],
```

| Key | Is |
| --- | --- |
| `index:<action>` | A header action of the list page |
| `edit:<action>`, `view:<action>` | A header action of the edit or view page |
| `table:<action>` | A record action of the list page's table |
| `create:create`, `edit:save` | The create or edit page's own form |
| `edit:<relationship>:<action>` | An action of a relation manager, such as attach, detach or a create |
| `<page>:<action>`, `<page>:table:<action>` | An action of a page that manages related records |

The tool is `filament_<action>_<model>`, such as `filament_refund_order`. It takes the record's key and one argument per field of the action's form. A call fills the form as a person would and runs the action with its `authorize()` and `visible()` checks, its validation, its hooks and its notifications, which come back in the answer.

- **Confirmation.** An action that asks for confirmation, is coloured `danger` or deletes a record answers first with a preview and a single-use handle.
- **Secrets.** A form with a `password()` field is refused until the action's entry in configuration names the field in `accept_secrets`.
- **Fields agents never fill.** `withholdInput` on the attribute, or `withhold_input` in the entry, keeps one out while the action is still served.
- **Dependent choices.** A select whose options follow earlier answers is asked through `options_for`, which returns the choices and runs nothing.
- **Reading the form.** With `readForm: true` on the attribute, or `'read_form' => true` in the entry, `read_form` answers what the form holds, as the tool takes it back, and runs nothing. Secrets, withheld fields and files are left out.
- **Files.** With `'files' => true`, a `FileUpload` or a `SpatieMediaLibraryFileUpload` takes a file the agent sent first, or one its user sent through an [upload link](https://laravel-mcp-bridge.kayed.dev/guide/uploads#an-upload-link). An agent never removes a file.

### What a save changes

An edit changes the fields the agent sends and no other, as a person's does who opens the form, changes a field and saves. What nobody can fill in the panel no agent fills: a `Hidden` field, a disabled or read-only one, or one the form does not show for these answers is refused by name.

A list is the exception. A `Repeater`, a `Builder`, tags or several choices are replaced whole, so an agent reads the form or the record first and sends everything that is to stay. Its tool says so.

An item of a list can hold what the form lets nobody fill, such as a key or a price it works out. It stays with its own item, and a save that would lose it is refused and says why. Give the items a key and let the page that reads the record show it, and an agent can change them, move them and add new ones:

```php
// The form
Repeater::make('lines')->schema([
    Hidden::make('id')->default(fn (): string => (string) Str::uuid()),
    TextInput::make('name'),
]);

// The infolist, which the agent reads
RepeatableEntry::make('lines')->schema([
    TextEntry::make('id'),
    TextEntry::make('name'),
]);
```

Bulk actions, wizards and buttons that only open a URL are not served, and `mcp-bridge:tools --refused` says why for each. [Actions](https://laravel-mcp-bridge.kayed.dev/sources/filament-actions) and [forms](https://laravel-mcp-bridge.kayed.dev/sources/filament-forms) have the rules.

## Connecting an agent

Filament tools are served on the package's `ops` server at `/mcp/ops`. Issue a token from the panel's "MCP tokens" page, or from the command line, then connect a client:

```bash
php artisan mcp-bridge:token you@example.com --name=Claude --scopes=tickets:read
php artisan mcp-bridge:connect claude --server=ops --token=mcpb_... --apply
```

`mcp-bridge:connect` also sets up Cursor, VS Code, Codex, Gemini, Copilot, Windsurf, ChatGPT and n8n. To see what an agent will find before connecting one:

```bash
php artisan mcp-bridge:tools --refused
php artisan mcp-bridge:lint
php artisan mcp-bridge:doctor
```

`--refused` lists every resource and action that was not served, with the reason.

## The panel pages

| Page | Address | Shown to | Does |
| --- | --- | --- | --- |
| MCP tokens | `/mcp-tokens` | Whoever passes the `viewMcpBridge` gate | A person issues and revokes their own tokens, with scopes, client and expiry |
| All MCP tokens | `/all-mcp-tokens` | Whoever passes the `manageMcpTokens` gate | An administrator sees, revokes and issues tokens for anyone |
| MCP activity | `/mcp-activity` | Whoever passes the `manageMcpTokens` gate | Every call an agent made: who, which tool, the outcome and when |

Without a gate, each page shows in the `local` environment only. Define the gates to open them elsewhere:

```php
Gate::define('viewMcpBridge', fn (User $user): bool => $user->is_staff);
Gate::define('manageMcpTokens', fn (User $user): bool => $user->is_admin);
```

Whoever passes `manageMcpTokens` can issue a token that acts as another user, so grant it as you would grant impersonation. `McpBridgePlugin::make()->issueForOthers(false)` takes that button away and leaves the rest of the page.

A plain token is shown once, with the address of each server under it. Revoking a token stops the agent at its next request, and work it already queued stops too. With `laravel/passport` installed, the token pages also list each person's OAuth connections and revoke them.

To register only some pages, or your own subclass of one that narrows whose tokens it lists:

```php
use KayedSpace\McpBridge\Filament\Pages\McpActivity;
use KayedSpace\McpBridge\Filament\Pages\McpTokens;

->plugin(McpBridgePlugin::make()->pages([McpTokens::class, McpActivity::class]))
```

## How a call is authorized

A call runs as the token's owner, inside the panel, on the panel's own guard:

1. The token must hold the tool's scope, and its owner must pass the tool's ability.
2. The owner must be let into the panel: `canAccessPanel()`, and email verification when the panel requires it.
3. The resource is asked as its pages ask it: `canAccess()`, then `canViewAny()`, `canView()`, `canCreate()` or `canEdit()` for the page the tool stands for.
4. An action is refused when it is hidden, disabled or not authorized for this person and record.

A tool can only take permissions away from what the person has in the panel, never add one. Every call writes one row to the audit trail, which the activity page reads.

## Translations and dark mode

The pages follow the panel's theme, light and dark. They ship in English and Arabic. To change the wording or add a language:

```bash
php artisan vendor:publish --tag=mcp-bridge-translations
```

## Good to know

- A panel with tenancy is not served until its entry switches it on, and a panel that requires a tenant subscription is not served at all.
- The tools of a nested resource take the key of the parent record, such as `project_id`, as a required input.
- The panel's `authMiddleware()` and multi-factor authentication are not asked on a tool call: a token is its own credential.
- The package runs Filament actions through members of Filament and Livewire that its tests pin by name. If an upgrade removes one, actions are refused with a message naming it instead of running half way.

## Going deeper in Filament

| Topic | Page |
| --- | --- |
| Every setting and refusal | [Resources](https://laravel-mcp-bridge.kayed.dev/sources/filament), [related records](https://laravel-mcp-bridge.kayed.dev/sources/filament-related-records), [actions](https://laravel-mcp-bridge.kayed.dev/sources/filament-actions), [forms](https://laravel-mcp-bridge.kayed.dev/sources/filament-forms), [panels](https://laravel-mcp-bridge.kayed.dev/sources/filament-panels) |
| The token and activity pages, and narrowing them for a team or tenant | [Filament guide](https://laravel-mcp-bridge.kayed.dev/guide/filament) |
| Scopes, abilities, confirmation and idempotency | [Security](https://laravel-mcp-bridge.kayed.dev/guide/security) |
| Binding tokens to a tenant | [Multi-tenancy](https://laravel-mcp-bridge.kayed.dev/guide/multi-tenancy) |
| A tool does not appear, or a call is refused | [Troubleshooting](https://laravel-mcp-bridge.kayed.dev/guide/troubleshooting) |

## The rest of the package

Filament is one of nine sources. The same tokens, scopes, audit trail and pages cover all of them, so an application can start with its panel and add the others later.

| Source | Serves | Page |
| --- | --- | --- |
| Routes | Your API routes, typed from their FormRequests, with their middleware and policies | [Routes](https://laravel-mcp-bridge.kayed.dev/sources/route) |
| Resources | Read-only context, such as the route list, the schedule and one record | [Resources](https://laravel-mcp-bridge.kayed.dev/sources/resource) |
| Commands | Artisan commands | [Commands](https://laravel-mcp-bridge.kayed.dev/sources/command) |
| Jobs | Queued jobs, dispatched as the agent's user | [Jobs](https://laravel-mcp-bridge.kayed.dev/sources/job) |
| Actions | Single-purpose action classes | [Actions](https://laravel-mcp-bridge.kayed.dev/sources/action) |
| Models | Eloquent models, through their policies | [Models](https://laravel-mcp-bridge.kayed.dev/sources/model) |
| Remote servers | Tools re-exported from another MCP server | [Remote](https://laravel-mcp-bridge.kayed.dev/sources/remote) |
| OpenAPI | Operations of an API your application calls | [OpenAPI](https://laravel-mcp-bridge.kayed.dev/sources/openapi) |

Guides for running it:

| Topic | Page |
| --- | --- |
| Install to a first working tool | [Getting started](https://laravel-mcp-bridge.kayed.dev/guide/getting-started) |
| How discovery, schemas and calls work | [How it works](https://laravel-mcp-bridge.kayed.dev/concepts/how-it-works) |
| Adding it to an application with a large API | [Adopting](https://laravel-mcp-bridge.kayed.dev/guide/adopting) |
| Claude, Cursor, VS Code, ChatGPT and other clients | [Connecting clients](https://laravel-mcp-bridge.kayed.dev/guide/connecting-clients) |
| Two servers, your own servers, and tools per module | [Servers and modules](https://laravel-mcp-bridge.kayed.dev/guide/servers-and-modules) |
| The token panel and JSON token API for applications without Filament | [Token panel](https://laravel-mcp-bridge.kayed.dev/guide/panel) |
| The audit trail and the `ToolCalled` event | [Audit and events](https://laravel-mcp-bridge.kayed.dev/guide/audit-and-events) |
| The kill switch, pruning and day-to-day running | [Operations](https://laravel-mcp-bridge.kayed.dev/guide/operations) |
| Every config key, attribute, command and error code | [Configuration](https://laravel-mcp-bridge.kayed.dev/reference/configuration), [attributes](https://laravel-mcp-bridge.kayed.dev/reference/attributes), [commands](https://laravel-mcp-bridge.kayed.dev/reference/commands), [error codes](https://laravel-mcp-bridge.kayed.dev/reference/error-codes) |

## Developing with it

| Topic | Page |
| --- | --- |
| Test your tools with `callMcpTool()` and a contract snapshot | [Testing](https://laravel-mcp-bridge.kayed.dev/guide/testing) |
| Extend the package from PHP | [PHP API](https://laravel-mcp-bridge.kayed.dev/reference/php-api) |
| Guidelines your coding agent picks up through Laravel Boost | [AI coding agents](https://laravel-mcp-bridge.kayed.dev/guide/ai-agents) |
| What changed in each release | [Changelog](https://github.com/kayedspace/laravel-mcp-bridge/blob/main/CHANGELOG.md) |
| Work on the package itself | [Contributing](https://github.com/kayedspace/laravel-mcp-bridge/blob/main/.github/CONTRIBUTING.md) |

## Security

Please report a security issue through a private [security advisory](https://github.com/kayedspace/laravel-mcp-bridge/security/advisories/new) on the repository, not a public issue.

## Credits

- [Ali Youssef Kayed](https://github.com/kayedspace)

## License

MIT. See the [license file](https://github.com/kayedspace/laravel-mcp-bridge/blob/main/LICENSE).
