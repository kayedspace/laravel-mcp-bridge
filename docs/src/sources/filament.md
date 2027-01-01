# Filament resources

A Filament source turns a Filament resource into two read tools, a list of its records and one record by its key, and, for what you list, a read tool per table of [related records](#related-records) and a change tool per [action](#actions). An agent gets what the same person would see in the panel, through the resource's own query, its own policy checks and the panel's own guard, because those are where the application already decided who sees what.

The tools are `filament_list_<models>` and `filament_get_<model>`: `filament_list_tickets` and `filament_get_ticket` for a resource over a `Ticket` model. The `filament_` prefix comes from [`naming.source_prefixes`](/concepts/naming#source-prefixes), so these tools never want the names of a route or a model tool over the same model.

## What it exposes

For each configured resource, two tools:

| Tool | Reads | Fields | Authorised by |
| --- | --- | --- | --- |
| `list` | The query the list page's table runs for this person, a page at a time: the page's `getTableQuery()`, which it may override, with every `modifyQueryUsing()` scope, the table's filters, search and sort, and the active tab applied by Filament itself | The table's columns | `Resource::canViewAny()` |
| `get` | `Resource::resolveRecordRouteBinding()`, which goes through `getEloquentQuery()` as the record's own page does; for a resource with no view or edit page, also the table's query, since its table is the only place the panel shows a record | The infolist's entries, or the table's columns when the resource has no infolist | `Resource::canView($record)` |

Both are read-only. Nothing creates, edits or deletes a record through them; what changes a record is an [action](#actions), and only one you list. What a record's relation managers show is not in its `get`: each is a [list of related records](#related-records) of its own.

A record the query does not return is not found, with the same answer as a record that does not exist: an agent cannot tell an archived or out-of-scope record from a missing one. A key the model's route binding refuses, such as a malformed UUID on a model with `HasUuids`, gets that answer too.

Each description names the panel as "the `<id>` panel", such as "the operations panel". To use other words, map the panel's id to them in `sources.filament.panel_names`: `['operations' => 'the back office']` makes it "with what the back office shows on its page". A panel not in the map keeps the default.

## What it needs to be opted in

The source is off by default, and needs `filament/filament` `^5.0`. Actions, lists of related records and the inputs of a list need [a version it is tested with](#filament-versions). Without Filament it is not registered and compiles to no tools; `mcp-bridge:doctor` says so when the source is on.

Each resource is listed under `sources.filament.resources` with the `scopes` and `abilities` a caller needs, or says the same with attributes on its own class, described under [declaring on the resource](#declaring-on-the-resource). A resource listed without both is refused like any other non-HTTP candidate, with "needs both #[McpScope] and #[McpAbility]". The gate checks both when listing tools and again on every call, as for every source; the [security page](/guide/security) has the full rule. To serve the whole panel instead, see [serving the whole panel](#serving-the-whole-panel).

A resource is also refused when:

| Refusal | Why |
| --- | --- |
| The class is not a Filament resource | There is nothing to read. |
| The panel is not registered, or no panel is the default | The panel decides the guard and the current panel the resource's code reads. |
| The resource is not registered on that panel, or on any of [several](#several-panels) | A resource the panel does not serve is not the panel's to show. |
| The panel has tenancy and its entry does not switch it on | Filament scopes a tenant's records with a global scope that only filters once a request has named the tenant. A tool call names none, so served it would list every tenant's records. [A panel with tenancy](#a-panel-with-tenancy) says how one is served. |
| No field can be read without a request | A tool with no fields would answer nothing. The refusal lists what was left out and why. |
| No list page, for `list`, or for `get` on a resource with no view or edit page | The list page's table decides which records the panel shows, so without it there is nothing to answer through. |

`mcp-bridge:tools --refused` lists these with their reasons.

### Declaring on the resource

Every setting of a `resources` or `actions` entry can be written on the resource class instead, so an application whose resources live in modules keeps each one's settings beside it, and the config file names none of them:

```php
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool]
#[McpScope('orders:read')]
#[McpAbility('view-orders')]
#[McpOutput(withhold: ['customer.address', 'image_urls.thumb'])]
#[McpParam('meeting_url', withhold: true)]
#[McpAction('edit:refund', scopes: ['orders:write'], abilities: ['refund-orders'], confirm: true)]
#[McpAction(['view:approve', 'view:reject', 'notes:table:detach'], exclude: true)]
class OrderResource extends Resource
{
    // ...
}
```

| Entry | On the resource class |
| --- | --- |
| Listed under `resources` | `#[McpTool]`, on a resource of a panel `sources.filament.panel` names. Its arguments are not read: each tool names and describes itself. |
| `'exclude' => true` | `#[McpIgnore]` |
| `scopes`, `abilities` | `#[McpScope('...')]`, `#[McpAbility('...')]`, one each |
| `withhold` | `#[McpOutput(withhold: [...])]`, dotted paths as the entry takes them |
| `withhold_input` | `#[McpParam('field', withhold: true)]`, one per field, reaching every action of the resource |
| `confirm => true` | `#[McpConfirm]` |
| `rate_limit` | `#[McpRateLimit(30)]`, or `#[McpRateLimit(10, perMinutes: 5)]` |
| An `actions` entry | `#[McpAction('<entry>', exclude:, scopes:, abilities:, confirm:, withholdInput:, rateLimit:, preview:)]`, keyed as the entry is, `confirm` taking `true` or `false`. It repeats, and one attribute may name several entries that share its settings. |

`#[McpGroup('orders')]` on the resource puts each of its tools in that group, as it does on a controller. `#[McpAction]` has its own attribute because an action is usually a closure, or a factory method that returns one, with no class or method of its own to carry `#[McpScope]` or `#[McpIgnore]`. It sits on the resource, not on a page or relation manager class, because its key names the page and relationship as the resource registers them, and one relation manager class may serve several resources. A relation manager carries the attributes of its own list alone: see [on the class that shows them](#on-the-class-that-shows-them).

An entry in configuration adds to what the resource declares, as a [route's entry](/sources/route) adds to its attributes, and never takes any of it away:

- `#[McpIgnore]`, `exclude: true` or an entry's `exclude` switches the resource or the action off, whatever lists it.
- A confirmation is asked for when either place asks for one, so an entry's `'confirm' => false` turns off only a confirmation the source infers, never `#[McpConfirm]` or `confirm: true`.
- `scopes`, `abilities`, `withhold`, `withhold_input` and `preview` add up.
- `rate_limit` is the entry's when it sets one.
- Under `expose = all`, the scope and ability for a tool's kind apply only when neither place names one.

Some settings stay in configuration. `panel` stays because the panel is where the resource is found. `accept_secrets` stays because, like `allow_denied`, it lifts a refusal, and nothing lifts a refusal from the code it keeps out. A resource's `preview` stays too: it matters only for a `get` that asks for a confirmation. Resources declare themselves only on a panel `sources.filament.panel` names. A resource read through any other panel keeps its entry naming `panel`, and its attributes apply beside it.

What the attributes withhold is compiled into each tool, because a call reads no attributes. Configuration is still read again on every call. `mcp-bridge:lint` reports an attribute on a resource that nothing reads, such as `#[McpTimeout]` or `#[McpTool(description: ...)]`, as `MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE`. A resource or action declared by attribute and then refused is an error, as a listed one is.

### Serving the whole panel

With `sources.filament.expose` set to `all`, every resource on each panel `sources.filament.panel` names is served, with every list of related records and every action its pages offer, as a person would find them there. Each takes the authority its entry does not name:

```php
// config/mcp-bridge.php
'filament' => [
    'enabled' => true,
    'expose' => 'all',
    'scopes' => ['read' => 'panel:read', 'write' => 'panel:write'],
    'resources' => [
        App\Filament\Resources\AuditLogResource::class => ['exclude' => true],
        App\Filament\Resources\OrderResource::class => ['withhold' => ['customer.address']],
    ],
    'actions' => [
        App\Filament\Resources\OrderResource::class => [
            'edit:delete' => ['exclude' => true],
            'edit:refund' => ['scopes' => ['orders:refund'], 'abilities' => ['refund-orders']],
        ],
    ],
],
```

| Tool | Scope | Ability |
| --- | --- | --- |
| `list`, `get` | `scopes.read` | `viewAny,<Model>`, the model policy's `viewAny` |
| A [list of related records](#related-records) | `scopes.read` | `viewAny,<Model>` and `viewAny,<Related>`, so both policies let the person in |
| A create (`create:create`, a list page's `create`) | `scopes.write` | `create,<Model>` |
| Any other action | `scopes.write` | `viewAny,<Model>` |
| Any tool of a [nested resource](#nested-resources) | as for its kind above | the one above, and `viewAny,<Parent>` for each parent |

The ability is written as Laravel's `can:` middleware writes one, so the person's own policy decides whether they see the tool at all, and every call then asks what the page and the action ask, as for a listed one. A token holding only the read scope sees no action.

#### Authority from the resource

Many panels decide who may open a resource in the resource itself, with `canAccess()`, `canViewAny()`, `canCreate()` or `getAuthorizationResponse()`, and leave the model policy to the application's other callers. Under the default `'authority' => 'policy'`, such a panel's tools are asked the policy, which may refuse the staff the panel lets in. Set `sources.filament.authority` to `resource` and the default ability asks the resource instead:

```php
'filament' => [
    'expose' => 'all',
    'authority' => 'resource',
    'scopes' => ['read' => 'panel:read', 'write' => 'panel:write'],
],
```

| Tool | Ability under `authority = resource` |
| --- | --- |
| `list`, `get`, a list of related records and any action but a create | `mcp-bridge.canAccess,<Resource>`: the person enters the resource's panel and `Resource::canAccess()` lets them in |
| A create | `mcp-bridge.canCreate,<Resource>`: the same, and `Resource::canCreate()` |

The package defines both abilities as gates. Each is asked as the person, inside the resource's panel, as Filament asks it on a page, so a resource that reads `Filament::auth()` or the current panel sees what it would see there. A person the panel would not let in has no tool; a resource that throws while it is asked hides the tool and the exception is reported, never read as yes.

A resource with no answer of its own is refused, with what it lacks: one that overrides none of those methods, and that skips authorization or whose model policy has no method for the operation. Filament lets everyone who enters the panel into such a resource, which is not an authority. Write one of the methods, or give the entry its own abilities. A list of related records also needs an answer for those records: `canViewForRecord()` on the relation manager or `canAccess()` on the page that manages them, or else the related resource's own answer or, without a related resource, a `viewAny` in the related model's policy. A relation manager that skips authorization asks neither, so it needs a `canViewForRecord()` of its own. An entry's own `abilities` always win, as under `policy`. Any value other than `resource` is `policy`.

What `all` finds, and how it is told apart:

- **Every list of related records**: the table of each relation manager on the view and edit pages, groups included, and of each page that manages related records. A relationship shown on more than one page is one tool, from the view page first, which more people may open than may edit the record.
- **Every action a page offers**: the list page's header actions and its table's record actions, the create page's form, the edit page's form and header actions, the view page's header actions, each relation manager's header and record actions on the edit and view pages, and on each page that manages related records, its header actions and its table's header and record actions. Actions inside a group count; bulk actions never do, and neither does an action placed inside a schema, such as a section's header actions. Nothing is asked of a visibility or authorisation closure, since nobody is signed in: a call asks them all. The tables are read for a blank record, so an action that `headerActions()` or `recordActions()` returns only for some records is not found, and nothing can say so: return it always, and decide with its own `visible()`.
- **One name, one tool.** An action on more than one page, such as a delete in the edit page's header and in the table, is served once, from the first page that can run it: edit, view, create, table, the list page's header, then a page that manages related records. An action that cannot run, such as one that opens a URL, never takes the name from one that can.
- **Two resources over one model**, such as `OrderResource` and `LedgerResource` over `Order`, are told apart by the resource's own name when it differs from the model's: `filament_list_orders` and `filament_list_ledgers`. Listed resources keep the names they have always had.
- **An entry overrides**: under `resources`, `relations` or `actions`, it may name its own `scopes`, `abilities`, `confirm`, `rate_limit`, `preview`, `withhold` and `withhold_input`. A resource or action somebody listed is served as listed, before anything `all` found.
- **`'exclude' => true` switches one off.** On a resource, its list, its get and every list of related records and action `all` would find on it, including those of a relation manager or a page that manages related records whose related resource it is (the one it names in `$relatedResource`, or else the panel's resource for its relationship's model); on a list of related records or an action, the tool by that name, which is not handed to the same one on another page. An action listed with its own settings is still served when its resource is excluded.

A tool is refused, with what it lacks, when the scope for its kind is unset or the model's policy has no method for its ability: write the method, or give the entry its own abilities. `mcp-bridge:lint` reports an unset scope once, as `MCP_BRIDGE_LINT_FILAMENT_SCOPE`. Since nobody listed what `all` found, a resource or a list of related records that cannot be served is a warning, and so are a page whose actions cannot be listed without a request, an action refused only because its form asks for a [secret](#secret-fields), and one whose form cannot be built for a blank record, whose message says what failed; any other action that cannot run is a note, shown by `mcp-bridge:lint --all`. Any other value of `expose` is `listed`.

### Several panels

`sources.filament.panel` takes one panel id or a list of them:

```php
// config/mcp-bridge.php
'filament' => [
    'enabled' => true,
    'panel' => ['admin', 'support'],
    'expose' => 'all',
    'scopes' => ['read' => 'panel:read', 'write' => 'panel:write'],
],
```

Every panel in the list is one the application named: a panel is never served for being registered. `expose = all` serves each one's resources and actions, and a resource of any of them may [declare itself](#declaring-on-the-resource).

| Question | Answer |
| --- | --- |
| Which panel is a resource read through? | Each panel of the list that registers it. A resource class two panels register gets its tools once per panel, each run inside its own. An entry's `panel` names one panel, or a list of them, and serves the resource through those only. |
| What are its tools named? | A resource of the first panel is named as with one panel: `filament_list_orders`. A resource of a panel after the first carries that panel's id: `filament_list_support_orders`, `filament_refund_support_order`. So two panels that each have an order resource both get their tools, and adding a panel renames nothing. Moving a panel to the front of the list renames its tools, so put the panel whose names clients already use first. Two names can still meet, as when the first panel shows a `SupportOrder` model beside a `support` panel's orders: the second is refused as a [collision](/concepts/naming#collisions), and a [`prefix`](#a-panel-s-own-settings) in the panel's entry gives it another word. |
| What is a tool's id? | `filament:<Resource>:<operation>` through the first panel a resource is served through, and `filament:<Resource>@<panel>:<operation>` through each further one. |
| Whose guard and whose door? | The tool's own panel's: its guard, its `canAccessPanel()` and its email verification rule, as [how it runs](#how-it-runs) describes. The door is asked when tools are listed and again on every call, so a person sees only the tools of the panels that let them in. |
| Which scope? | Under `expose = all`, `scopes.read` and `scopes.write` are the default for every panel in the list, so a token holding `panel:read` reads every panel its owner may enter. A panel's [own entry](#a-panel-s-own-settings) gives that panel scopes of its own, and a resource's entry or class gives one resource its own. |
| What is an empty list? | No panel, so every resource is refused. Only `null` means Filament's default panel. |

`mcp-bridge:doctor` names each panel in the list that is not registered. An entry's `panel` may still name a panel outside the list, whose tools keep the bare names.

### A panel's own settings

A panel in the list is written as its id, or as its id keyed to the settings that differ for it:

```php
// config/mcp-bridge.php
'filament' => [
    'enabled' => true,
    'expose' => 'listed',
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

What a panel's entry leaves out is what `sources.filament` says, so a panel written as its id alone is served as the source is.

| Key | Effect |
| --- | --- |
| `expose` | [`sources.filament.expose`](#serving-the-whole-panel) for this panel. Any value but `all` is `listed`, so a typo never serves more. |
| `authority` | [`sources.filament.authority`](#authority-from-the-resource) for this panel. Any value but `resource` is `policy`. |
| `scopes` | `read` and `write` for this panel's tools under `expose = all`. A kind left out is the source's. |
| `rate_limit` | A limit for this panel's tools, or one for `read` and one for `write`. A tool's own entry or `#[McpRateLimit]` beats it, and it beats `sources.filament.rate_limit`. Anything that is neither refuses the panel's tools. |
| `confirm_changes` | [`sources.filament.confirm_changes`](#every-change-asks-first) for this panel, so one panel's changes can ask while another's do not. |
| `files` | [`sources.filament.files`](#files) for this panel, so agents may send files to one panel's forms and not another's. |
| `prefix` | The word this panel's tool names carry: `desk` names `filament_list_desk_orders`. An empty string names them bare, as the first panel's are. Unset, it is the panel's id for a panel after the first and nothing for the first. |
| `group` | A group, or a list of groups, every tool of this panel is in, beside what its resource declares with `#[McpGroup]`. A server whose `groups` names it serves the panel: see [where a tool lands](/guide/servers-and-modules#where-a-tool-lands). |
| `tenancy` | `true` serves [a panel with tenancy](#a-panel-with-tenancy). Read from the panel's own entry only. |

`mcp-bridge:lint` reports a panel whose entry sets `expose = all` and leaves a scope unset as `MCP_BRIDGE_LINT_FILAMENT_SCOPE`, naming the entry.

### A panel with tenancy

A panel with tenancy is refused unless its entry says `tenancy` and the application binds [`ResolvesTenant`](/guide/multi-tenancy#binding-tokens-to-a-tenant):

```php
// config/mcp-bridge.php
'panel' => ['app' => ['tenancy' => true]],
```

Binding `ResolvesTenant` is not only this panel's switch: it also turns [token binding](/guide/multi-tenancy#binding-tokens-to-a-tenant) on for the whole application, so a package token issued without a tenant is refused from then on. [Tokens issued before binding](/guide/multi-tenancy#tokens-issued-before-binding) says what to do with them.

The setting is the application's statement that the key `ResolvesTenant::current()` answers with is the key of this panel's tenant model. Every call then runs inside that tenant, as a request to the panel under that tenant would: Filament's own scope filters the panel's resources to it, and a record a call creates is given it.

| Rule | Why |
| --- | --- |
| The tenant is never an input | An agent that could name a tenant could read another one's records. The tenant is the one the request belongs to. A package token on the `mcp-bridge` guard is bound to it, so the guard has already refused one presented anywhere else. An OAuth or Sanctum token is bound to nothing, and for those it is the next rule but one that keeps a person out of a tenant that is not theirs. |
| The tenant is found by its key | `current()` answers with a key. The slug a panel URL carries is the route's, and is never read. |
| The person must belong to the tenant | The user model implements Filament's `HasTenants`, and its `canAccessTenant()` is asked when tools are listed and on every call, as the panel's own middleware asks it. |
| Every way of not knowing refuses | A request that belongs to no tenant, a key no tenant has, a user who is not `HasTenants`: the panel's tools are not listed and a call answers that the user may not use the panel. Filament's scope filters nothing while no tenant is set, so nothing runs without one. |
| A panel that requires a tenant subscription is refused | Its billing middleware does not run for a tool call, so nothing would check the subscription. |

A resource that opts out of tenant scoping, with `$isScopedToTenant = false`, is read across tenants, as the panel reads it. The panel's `tenantMiddleware()` does not run for a tool call: what it starts for a request belongs in the tenancy middleware of the MCP server's route.

::: warning
When the tenant must be known depends on who answers for the tool. With `authority = resource` the resource is asked at the gate, inside the panel and its tenant, before [`execution.middleware`](/reference/php-api#middleware-around-a-call) runs. A call made outside HTTP, such as `mcp-bridge:call`, then needs the tenant set before the call starts, as when the command runs inside the tenant's context. With a model policy, or an entry's own abilities, the ability is asked at the gate outside the panel, where `Filament::getTenant()` is `null`, and the panel's door and the tenant are asked where the tool runs, after that middleware. A list asks the door of every tool, so a list made where no tenant is known shows none of the panel's tools.
:::

### Compiling with nobody signed in

The manifest compiles at `optimize` and `mcp-bridge:cache`, with nobody signed in and no tenant. A resource whose `table()`, `infolist()`, tabs or forms read settings or the database finds nothing there. The source reads every resource inside [`schema.context`](/concepts/schema#rules-that-need-request-state), the class where the application starts what its rules need, such as a stand-in tenant, so the same class serves both.

A resource that still throws while it is read is refused with the exception's message, as `cannot be read without a request: ...`. Its tools are left out and every other tool compiles: one resource never fails the build.

## Example

```php
// config/mcp-bridge.php
'sources' => [
    'filament' => [
        'enabled' => true,
        'panel' => 'admin',
        'resources' => [
            App\Filament\Resources\TicketResource::class => [
                'scopes' => ['tickets:read'],
                'abilities' => ['view-tickets'],
            ],
        ],
    ],
],
```

```php
// A gate ability the token's owner must pass, beside the resource's own policy.
Gate::define('view-tickets', fn (User $user): bool => $user->is_staff);
```

| Resource key | Meaning |
| --- | --- |
| `scopes`, `abilities` | The authority a caller of this application needs. Required, unless `expose` is `all`, which supplies [defaults](#serving-the-whole-panel). |
| `exclude` | `true` keeps the resource from being served, and under `expose = all` every action found on it. |
| `panel` | The panel this resource is served through, or a list of them. Defaults to every panel of `sources.filament.panel` that registers the resource, and to Filament's default panel when that is `null`. |
| `confirm` | `true` or `false`: ask for [confirmation](/guide/security#destructive-calls-and-confirmation) whatever the tool's safety says. Unset, a tool asks when it is destructive and `security.destructive` is `confirm`. |
| `rate_limit` | A limit for this resource's tools, such as `30/minute`, over `sources.filament.rate_limit`. |
| `preview` | Fields of the record a confirmation names beside its title. Only a field `get` shows and the resource does not withhold; anything else refuses the tool. |
| `withhold` | Field names, exactly as the table or infolist names them (`customer.address`), a name above them (`customer`, for all of a customer's fields), or a key inside a field's own value (`meta.internal`), that list and get never read and no answer or preview of this resource's tools ever carries. The record key cannot be withheld, since `get` takes it. `security.withhold` applies on top, to every tool. |

## The fields come from the resource

The fields are read once, when the manifest compiles, and stored as names: no Filament object and no closure reaches the manifest. A column or entry is a field when somebody may see it and its value is the attribute it names; [who sees it](#who-sees-a-field) is asked on every call.

| A column or entry that is | Is |
| --- | --- |
| Plain: `TextColumn::make('title')`, `TextEntry::make('author.name')` | A field, read by name |
| Hidden outright: `->hidden()`, `->visible(false)` | Left out |
| Shown or hidden by a closure: `->hidden(fn () => ...)`, `->visible(fn () => ...)`, `hiddenOn()`, `visibleOn()` | A field, given to [whoever is shown it](#who-sees-a-field) |
| Shown or hidden by JavaScript: `hiddenJs()`, `visibleJs()` | Left out, since only a browser can decide it |
| Inside a layout component that is hidden outright, or by JavaScript, in the table (`Split`, `Stack`, `Panel`) or the infolist (`Section`, `Grid`, `Tabs`, ...) | Left out with it |
| Inside an infolist layout component with `relationship()`: `Group::make()->relationship('author')` around `TextEntry::make('name')` | A field through that relationship, `author.name`, as an entry written that way is. A closure on it is asked about the author |
| Inside an infolist layout component with a `statePath()` of its own | Left out, since its names are no longer paths on this record |
| Computed by a closure: `->state(fn () => ...)`, `->getStateUsing(...)` | Left out |
| An aggregate the table adds to its own query: `->counts()`, `->exists()`, `->avg()`, `->max()`, `->min()`, `->sum()` | Left out |
| Toggled hidden by default: `->toggleable(isToggledHiddenByDefault: true)` | A field a list returns [when asked for it](#narrowing-a-list-as-its-table-does), since the person can show it |
| A repeatable entry: `RepeatableEntry::make('replies')->schema([TextEntry::make('body')])` | The field `replies.body`, a list with one value per item: a related record, or an entry of a list the record keeps in a column |
| Named after a relation itself: `TextEntry::make('author')` | A field that is always empty, because its value would be the whole related record |
| An image: `ImageColumn`, `ImageEntry`, and the image columns and entries built on them | Left out, so an image's address never reaches an agent |

### Who sees a field

Whether a field is shown is asked on every call, as the person the call runs for, and never stored. A field they are not shown is absent from the answer, a confirmation's `preview` included.

| Visibility decided by | Asked |
| --- | --- |
| The person: `->visible(fn () => auth()->user()->is_lead)` | On every call, as them |
| The record: `->hidden(fn (Order $record) => $record->sealed)` | For the record of a `get`, and for each row of a list. A table without a layout evaluates its columns with no record for the header, so a column's closure takes `?Order $record`; a column hidden there is hidden on every row |
| The page: `hiddenOn()`, `visibleOn()`, `fn ($livewire) => ...` | Of the view page for an infolist, mounted as the person opens it, and otherwise of the list page |
| A layout around it: `Section`, `Grid`, `Tabs`, `Split`, `Stack` | With the field, which is shown only when all of them are |
| An item of a `RepeatableEntry` | For each item. A hidden item is `null` in place, so that `replies.body` and `replies.author` still line up; a field shown on no item is left out |
| A plain boolean worked out per request: `->hidden(auth()->user()?->is_intern ?? false)` | On every call too, when it shows the field to nobody signed in. One that hides it there is indistinguishable from `->hidden()`, so the field is left out for everyone: write it as a closure |

When two entries share a name, such as the value for some people and a mask for the rest, the field is shown where the one that reads the attribute is.

The values come from the record that page holds, so an entry for something the page works out as it finds the record, such as a count from `loadCount()` in `resolveRecord()`, is answered as the panel shows it. A confirmation's preview reads it there too. An attribute in the model's `$hidden` is never sent, even when the page calls `makeVisible()`.

A closure that throws has not said the field may be shown, so the field is left out and the exception reported. When the view page itself does not open, because its `mount()` needs something only a browser's request carries, the exception is reported and `get` answers with the fields no closure decides.

An absent field may also be an empty one, since [`output.drop_nulls`](/reference/configuration) removes `null` values by default. To keep a field from agents that a person sees in the panel, name it in the resource's `withhold`, which no closure overrides.

The record's key is always the first field, so every row of a list carries what `get` takes. `mcp-bridge:lint` names every field it left out, and why, as `MCP_BRIDGE_LINT_FIELDS_OMITTED`, saying each reason once with the fields it covers. To expose a field that was left out, give it a plain attribute, and a closure where only some people may see it.

A field is the raw value of the attribute or relation it names, not what the column renders: `formatStateUsing()`, `money()`, `date()` and the like are presentation, and the agent gets the value underneath. A model's `$hidden` and `$visible` are respected at every step of a dotted name, so `secret` in `$hidden` is never sent however the table lists it. Hiding a value by formatting it is not a way to keep it from an agent; `$hidden` and the policy are.

The relations the fields walk through are eager loaded with the page, so a list is not one query per row and an application that forbids lazy loading still answers.

## How it runs

A call runs as the token's owner, with the panel made current (`Filament::setCurrentPanel()`), the actor set on the panel's own guard as well as the token guard, and the panel's guard made the default guard for the length of the call. Filament asks its questions of the panel's guard, and inside an MCP request the default guard is the package's token guard, so without this every check would see nobody and deny; a resource's code that asks `auth()` or `Gate` sees the actor too. On [a panel with tenancy](#a-panel-with-tenancy) the tenant is set too, with Filament's tenancy scope registered as a request to the panel registers it. Both guards, the default guard, the current panel and the tenant are put back when the call ends, whatever it answered.

Before anything is read, the actor must be let into the panel, as Filament's own `Authenticate` middleware asks, which a tool call never passes through. The panel's other middleware does not run either: anything added with `authMiddleware()` is not asked, so a person a panel would stop there still gets an answer here if the checks below pass. Multi-factor authentication is not asked: a token is its own credential.

- The actor must be an instance of the model the panel guard's user provider signs in. A token owner from another table is refused, rather than having the panel's policies asked about someone who happens to share an id.
- A `FilamentUser` must pass `canAccessPanel($panel)`. Any other user is let in only in the `local` environment, as Filament does.
- When the panel requires email verification, a user that implements `MustVerifyEmail` must have verified one.

Then, as every page of a resource does on mount, the call asks `Resource::canAccess()`, which is `canViewAny()` unless the resource overrides it. After that `list` asks `canViewAny()` and `get` asks `canView($record)`, and a denial answers `MCP_BRIDGE_FORBIDDEN`. A resource with no policy for the operation is allowed, because that is what Filament does; write the policy method if the panel should refuse.

`list` returns the records in the table's own order, with the key last so that rows tying on the sort never land on two pages or none. It takes `page` and `per_page`, as a [model list](/sources/model) does: `per_page` is capped at `output.max_items` (`25`) and defaults to `15`. The answer carries `current_page`, `per_page` and `total` under `pagination`.

### Narrowing a list as its table does

A list also takes what the table lets a person narrow and order it by, read from the table when the manifest compiles:

| Input | Offered when | Takes |
| --- | --- | --- |
| `fields` | Always | A list of the columns to return, less those withheld or redacted. The record's key comes with every row, named or not |
| `search` | The table has a search box | Text, searched as the search box searches it |
| `sort` | A column is `sortable()` | One column name, or `-` and the name for descending: `-created_at` |
| `tab` | The list page has `getTabs()` | One tab key |
| `filter.<name>` | The table has filters | A filter with one field takes its value: `filter.status` for a `SelectFilter`, a boolean for a `TernaryFilter`. A filter with several takes each by name: `filter.created.from` |

A `SelectFilter`'s options become an enum when they are written down or name an enum, and never when a closure or a relationship works them out. One with `relationship()` takes the related record's key, which the agent finds through that resource's read tool; it is not offered when the relation, its title or its foreign key is withheld, and its description says so when no resource of the panel serves the related model, since the keys then come only from what other tools return. A `QueryBuilder` filter is left out, since its nested constraints are not one input, and so is a filter whose form has no field an agent can fill. The lint names both.

Without `fields`, a list returns the columns the table shows by default, so one with `toggleable(isToggledHiddenByDefault: true)` is off until `fields` names it, and the input's description says which those are. A table laid out with `Split` or `Stack` has no toggles, and returns every column it shows. Naming few columns is also how an agent keeps a wide table from filling its context.

Each of the others runs through Filament's own path on the mounted list page: the agent's values are set as the person's would be, over the defaults the page mounted with, and the query is the table's filtered and sorted query. A filter's default, the table's default sort and the default tab therefore apply to a list that leaves them out, as they do on the page. A filter sent as `null`, or a toggle sent as `false`, clears its default, as a person can.

Whether a person may use one is asked on every call, as them. A filter hidden from them, a column they cannot see or a tab not shown to them answers `MCP_BRIDGE_VALIDATION` naming the input, never a list that quietly ignored it. A sort, or a select or ternary filter, on a field the resource withholds, that `security.redact` or `security.withhold` names, or that the model hides with `$hidden` or `$visible`, is not offered, and neither is search when the table searches such a field, because each would answer the hidden value a row at a time. What counts is the field compared, not the name of the input: a column with `sortable(['salary'])` or `searchable(['salary'])`, and a filter with `->attribute('orders.salary')`, go with `salary`. What a closure of the table's own compares, such as `sortable(query: ...)` or a filter's `query()`, cannot be read, so withhold the field by the name of that column or filter as well. A sort on a column hidden until the person shows it (`toggleable(isToggledHiddenByDefault: true)`) is not offered either, since Filament does not apply it.

Each part of the table is read on its own: tabs whose badges, or a filter whose form, cannot be read without a request cost that input, which the lint names, and never the list. `get` takes the resource's record route key, which is the model's route key unless the resource sets `$recordRouteKeyName`.

## Related records

A relation manager on a resource's view or edit page, and a page that extends `ManageRelatedRecords`, each show the records one record is related to. Each such table can be a read tool of its own: one owner's records, searched, sorted, filtered and narrowed as [any other list](#narrowing-a-list-as-its-table-does).

Nothing is served unless you list it, by page and relationship under `sources.filament.relations`, with its own `scopes` and `abilities`. Who may read orders has not been given leave to read what is written about them, so the resource's authority is never borrowed:

```php
// config/mcp-bridge.php
'sources' => [
    'filament' => [
        'enabled' => true,
        'relations' => [
            App\Filament\Resources\OrderResource::class => [
                'view:notes' => ['scopes' => ['orders:read'], 'abilities' => ['view-orders']],
                'payments:table' => ['scopes' => ['payments:read'], 'abilities' => ['view-payments'], 'withhold' => ['reference']],
            ],
        ],
    ],
],
```

| Entry | Is |
| --- | --- |
| `view:<relationship>`, `edit:<relationship>` | The table of the relation manager for that relationship on the view or edit page |
| `<page>:table` | The table of a page that manages related records, by the page's name in `getPages()` |

An entry also takes `withhold`, `confirm`, `rate_limit` and `exclude`, as a resource's does. Two entries for one relationship want one name, so one is served and the other refused as `MCP_BRIDGE_NAME_TAKEN`: list the page you mean.

The tool is `filament_list_<model>_related_<relationship>`, such as `filament_list_order_related_notes`. The word `related` keeps it apart from `filament_list_order_notes`, which is the list of a resource over an `OrderNote` model and reads the notes of every order.

### On the class that shows them

The relation manager, or the page that manages related records, can say the same with attributes on its own class:

```php
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool]
#[McpScope('orders:read')]
#[McpAbility('view-orders')]
#[McpOutput(withhold: ['internal'])]
class NotesRelationManager extends RelationManager
{
    // ...
}
```

`#[McpTool]` serves the list, for every resource of a panel `sources.filament.panel` names that shows the class. A relation manager on both pages is served from the view page, unless a `relations` entry names the edit page. `#[McpConfirm]`, `#[McpRateLimit]`, `#[McpGroup]` and `#[McpIgnore]` are read too, and an entry adds to them as it does to [a resource's](#declaring-on-the-resource). They concern the list alone: what the relation manager's buttons do is still declared on the resource, with `#[McpAction]`.

### What a related list answers

A call names the owner by the key `get` takes, and is answered as the person would be on that page:

1. The owner is found through its resource's own query, so one the resource hides is not found, and neither is anything related to it.
2. The page is mounted, which asks whether the person may open it. A relation manager the page leaves out in `getRelationManagers()`, or whose `canViewForRecord()` says no, is refused with `MCP_BRIDGE_FORBIDDEN`, and so is a page whose `canAccess()` does.
3. The rows come from the table's own query, with the properties `NotesRelationManager::make([...])` sets, its tabs, filters and default sort, and never from another owner.
4. Each column's visibility is asked [as for any list](#who-sees-a-field).

Every row carries the related record's key. An action on one, such as `edit:notes:delete`, takes it as `note_id`: the relationship's name, singular and in snake case, and the key's, so `order_item_id` for `orderItems`. The list's description says so when you serve such an action. Where a table lets a record be attached twice with `allowDuplicates()`, its key does not say which of the two is meant, so each row carries `note_id` itself, the key of the link, and that is what the actions take.

A column of the link between the two, `TextColumn::make('pivot.role')`, is a field like another, unless the pivot model hides it in `$hidden`. Filament also puts the link's columns on the related record, so a table may name the same one `role`, and a filter may name it by its table, `memberships.role`. A name withheld or hidden is held back under all three.

### What is kept back

A field of the related records is withheld when any of these name it, and then no search, sort or filter on it is offered either:

- the `withhold` of an entry for that relationship, or the `#[McpOutput(withhold:)]` of the class that shows it. It counts for the relationship on every page, and for the search of its [attach and associate actions](#choices-worked-out-from-earlier-answers);
- the `withhold` of the related resource: the one the class names in `$relatedResource`, or else the panel's resource for the related model;
- the `withhold` of the owner's resource, by its path through the relationship: `notes.body`. One that names the relationship, `notes`, refuses the list.

A list is refused when the entry is not one of the two forms above, the page or relationship does not exist, or no column can be read without a request.

## Nested resources

A resource [nested](https://filamentphp.com/docs/5.x/resources/nesting) under another has its parent's key in the URL of every page. Its tools take that key as a required input, before their own: with a `TaskResource` whose `$parentResource` is `ProjectResource`, `filament_list_tasks` takes `project_id`, `filament_get_task` takes `project_id` and `id`, and so do its creates, its edits, its other actions and its lists of related records.

The input is the parent's name in the URL and the key its resource finds a record by, joined with an underscore: `project_id`, or `project_slug` when `ProjectResource` finds a project by its slug. A resource nested twice takes both keys, the outermost first.

On every call:

1. each parent resource's `canAccess()` lets the person in, before any record is looked for, and then the resource's own;
2. each parent is found through its own resource, and under its own parent, as the page finds it. One the panel would not show, or a key left out, is answered with `MCP_BRIDGE_NOT_FOUND`;
3. the page opens under that parent, so a list holds its records alone, a record of another parent is not found, and a create makes the record under it.

Under `expose = all`, each parent has to answer for the person as well as the resource: `viewAny,<Parent>`, or with `authority = resource` the parent resource's own check. A tool is refused when a parent has no such answer, and the refusal names it. `'exclude' => true` on the parent switches off the parent's own tools, not those of the resources nested under it.

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.filament.enabled` | `false` | Switch the source on. |
| `sources.filament.panel` | `null` | The panel every resource is read through unless its own entry names one. `null` is Filament's default panel. A list of ids serves [several panels](#several-panels), and an id keyed to an array gives that panel [its own settings](#a-panel-s-own-settings). |
| `sources.filament.panel_names` | `[]` | The words a tool description uses for a panel, by panel id, such as `['admin' => 'the back office']`. A panel not listed is "the `<id>` panel". |
| `sources.filament.resources` | `[]` | Resource classes, each with its `scopes`, `abilities` and optional `panel`. The same can be written on the resource class: see [declaring on the resource](#declaring-on-the-resource). |
| `sources.filament.relations` | `[]` | Resource classes, each with the `'<page>:<relationship>'` or `'<page>:table'` entries to list and their `scopes` and `abilities`, or `#[McpTool]` on the class that shows them. See [related records](#related-records). |
| `sources.filament.actions` | `[]` | Resource classes, each with the `'<page>:<action>'` entries to serve and their `scopes` and `abilities`, or `#[McpAction]` on the resource class. See [actions](#actions). |
| `sources.filament.authority` | `'policy'` | Under `expose = all`, what the default ability asks: the model policy, or with `resource` the resource itself. See [authority from the resource](#authority-from-the-resource). |
| `sources.filament.rate_limit` | `null` | A rate limit for every Filament tool whose entry sets none, such as `30/minute`, or one for reads and one for changes: `['read' => '60/minute', 'write' => '10/minute']`. |
| `sources.filament.confirm_changes` | `false` | Every create, edit and action asks for a confirmation before it runs. See [every change asks first](#every-change-asks-first). |
| `sources.filament.files` | `false` | A form's file fields take the id of a file sent first. See [files](#files). |
| `sources.filament.modal_in_confirmation` | `false` | A confirmation also states the action's own modal heading and description. See [destructive actions](#destructive-actions). |

The shipped `ops` server lists `filament` among its sources, so these tools land on `/mcp/ops`, behind `auth:mcp-bridge`. Set `sources.filament.server` to place them elsewhere; the full order is in [where a tool lands](/guide/servers-and-modules#where-a-tool-lands).

## Actions

A Filament action is what a person clicks to make or change a record: a button in the header of a resource's list, edit or view page, a record action in its table, a relation manager's button, a button on a page that manages related records, or the Create and Save buttons of its create and edit pages. The source can serve one as a tool that runs it the way its modal or page would, with the form filled from the agent's arguments, its `before()` and `after()` hooks, its validation, its `authorize()` and `visible()` checks, and its notifications.

Nothing is served unless you list it. Each action is opted in by resource, page and name under `sources.filament.actions`, or by an `#[McpAction]` on the resource class (see [declaring on the resource](#declaring-on-the-resource)), with its own `scopes` and `abilities`:

```php
// config/mcp-bridge.php
'sources' => [
    'filament' => [
        'enabled' => true,
        'actions' => [
            App\Filament\Resources\OrderResource::class => [
                'edit:refund' => ['scopes' => ['orders:write'], 'abilities' => ['refund-orders']],
                'table:archive' => ['scopes' => ['orders:write'], 'abilities' => ['archive-orders']],
            ],
        ],
    ],
],
```

An action entry takes `confirm`, `rate_limit` and `preview` as a resource entry does, `accept_secrets`, described under [secret fields](#secret-fields), and `withhold_input`, described under [fields an agent never fills](#fields-an-agent-never-fills). Its `preview` may also name a field of the action's form, which shows what the agent will write:

```php
'table:rename' => ['scopes' => ['orders:write'], 'abilities' => ['rename-orders'], 'confirm' => true, 'preview' => ['title']],
```

An entry names where the person would click:

| Entry | Is | The tool takes |
| --- | --- | --- |
| `index:<action>` | A header action of the list page, such as a modal create or an export | The action's form |
| `edit:<action>`, `view:<action>` | A header action of the edit or view page | The record's key and the action's form |
| `table:<action>` | A record action of the list page's table | The record's key, [the table's `tab` and `filter`](#the-row-a-table-action-acts-on) and the action's form |
| `create:create` | The create page's form, submitted as its Create button does | The page's form |
| `edit:save` | The edit page's form, submitted as its Save button does | The record's key and any fields of the page's form: the record's values fill the rest, so a call names only what it changes |
| `edit:<relationship>:<action>`, `view:<relationship>:<action>` | An action of the relation manager for that relationship on the edit or view page: a header action such as create, attach or associate, or a record action such as detach. Filament makes a relation manager read-only on a view page unless its `isReadOnly()`, or the panel, says otherwise, so list those that change something under `edit` | The owner's key; for a record action, also the related record's key, as `<relationship, singular, in snake case>_<key>`: `note_id`, and the table's `tab` and `filter`; and the action's form |
| `<page>:<action>`, where `<page>` is a `ManageRelatedRecords` page of the resource | A header action of that page | The owner's key and the action's form |
| `<page>:table:<action>`, for such a page | An action of that page's table: a header action such as create or attach, or a record action | As for a relation manager: the owner's key, the related record's key and the table's `tab` and `filter` for a record action, and the action's form |

An action's authority is never the resource's: a resource listed under `resources` for reading gives none of its actions anything, and an entry without both `scopes` and `abilities` is refused like any other non-HTTP candidate. The resource needs no entry under `resources` for its actions to be served.

The tool is `filament_<action>_<model>`: `filament_refund_order`, `filament_create_order`, `filament_save_order`; a relation manager's, or a page's that manages related records, adds the relationship, `filament_create_order_notes`. The record's key has the name `get` takes it by, and each field of the form is an argument of its own. Two entries with the same action name on one resource, such as `edit:archive` and `table:archive`, want the same name: one is served and the other refused as `MCP_BRIDGE_NAME_TAKEN`, so list the one you mean. The action's own name is used as it is: `naming.verbs` maps route names only, so an action named `show` is `filament_show_order`, never the resource's `filament_get_order`.

### The row a table action acts on

A person who clicks a button on a row of a table first has to see the row, so a record action of a table takes the `tab` and `filter` its [list](#narrowing-a-list-as-its-table-does) takes. Without them the row is looked for in the table as it opens. An order that a default filter hides, such as a void one, is found when the call clears that filter, `filter: {not_void: false}`, as the person would clear it.

A `RestoreAction` works this way: a deleted record is on no page of the resource, and its table lists it once the `TrashedFilter` asks for it, so the call sends `filter: {trashed: true}`.

The table's own query applies to every call, with every `modifyQueryUsing()` scope, so no filter reaches a record the table never shows this person. An input the list leaves out, such as a filter on a withheld field, is left out here too, and one this person's table does not have is refused by name. When the action's own form has a field named `filter` or `tab`, that name is the form's, and the table's input is left out.

### What a call checks

A call runs as a read does: as the token's owner, on the panel's guard, with that guard the default one for the call. That matters more here, because an action's `authorize()` goes through `Gate` and its `visible()` and `hidden()` closures usually read `auth()`, both of which ask the default guard.

In order, a call:

1. lets the actor into the panel and asks `Resource::canAccess()`, as a read does, and for a [nested resource](#nested-resources) that of each parent first;
2. finds the record through `Resource::resolveRecordRouteBinding()`, so a record the resource's query hides is not found, with the same answer as one that does not exist, and so is a key the model's binding refuses, such as a malformed UUID on a model with `HasUuids`;
3. opens the page as Filament does on mount: the list page asks `canViewAny()`, the create page `canCreate()`, the edit page `canEdit($record)`, the view page `canView($record)`, and a table action finds the record again through the table's own query, narrowed by the [`tab` and `filter`](#the-row-a-table-action-acts-on) the call sends;
4. for a relation manager, asks that the page shows it and its `canViewForRecord()` lets the person in, as the page does before it shows one, and finds a related record through the relation manager's own table query, so a record of another owner is not found; a page that manages related records asks its own `canAccess()` for the owner, as Filament does on mount, and finds a related record through its table's query the same way;
5. refuses with `MCP_BRIDGE_FORBIDDEN` an action that is hidden, disabled or not authorised for this actor and record;
6. fills the form as the action fills it, `fillForm()` and defaults included, then gives it [the arguments](#what-an-answer-changes) one field at a time, in the form's order, running each field's `afterStateUpdated()` as typing into it would, so a field that clears a later one clears it before the later answer is given;
7. runs the action, or submits the page, Filament's validation first.

A field in `security.fill_from_auth` (`user_id` by default) is filled with the caller's id when the call makes a record: a list page's create, a relation manager's create, the create of a page that manages related records, `create:create`. On a record that exists it is left as the record has it, because the policy that allowed the change was asked "may update", never "may reassign". The same holds inside a group or a `KeyValue`, for a name such as `meta.owner_id`, and in a list's items, for one such as `lines.*.owner_id`, or `lines.*.tags.owner_id` where `tags` is a `KeyValue`: a create fills it in every item, and on a record that exists the whole list is not an argument, since one sent would take the place of the items and of whose each one is.

A record action with no `authorize()` is still bounded by the resource's query and by the page's own check, because the record is found through both. On a table, a record that the call's `tab` or `filter` brings into the list is bounded by the table's query instead.

### What it answers

| Outcome | Answer |
| --- | --- |
| The action ran | `action`, `status: success`, the `record` it made when it made one, the `notifications` it sent (title, body and status, as text), the `redirect` it would have sent the person to, which is not followed, and the `time_zones` each time field read its answer in. Whatever the action's closure returns is not sent. |
| The page form was submitted | The same, with `action` `create` or `save` and the record's key. |
| Either sent a danger notification | The same, with `status: uncertain` and a `message` that tells the agent to read the notifications and check the record before it tries again. Its code is `MCP_BRIDGE_UNCERTAIN`. |
| The form did not validate | `MCP_BRIDGE_VALIDATION`, with the errors under the field names the tool takes. Nothing ran. |
| The action called `halt()` or `cancel()` | `MCP_BRIDGE_FILAMENT_STOPPED`. Anything it wrote before stopping stays written unless it runs in a database transaction. |
| The action called `failure()` | `MCP_BRIDGE_FILAMENT_FAILED`, with its failure notification. |
| The action threw | `MCP_BRIDGE_SERVER_ERROR`, as any source's exception does. |

An action that catches its exception, sends `Notification::make()->danger()` and returns has run to its end, and part of its work may be saved. So the answer is not an error, which a client would retry, and not a success either. The audit trail records the call as `failed`, and a retry with the same [idempotency key](/concepts/output-and-errors#retries-and-idempotency-keys) is given this answer rather than run again. A danger notification sent beside a success one counts the same. For a problem the agent may retry safely, call `$action->failure()` or `$action->halt()` instead.

The page is never rendered and the call needs no session: notifications are read rather than queued for a browser.

### Destructive actions

Filament's `requiresConfirmation()` is a modal in the browser and never reaches the server, so a tool call would pass straight through it. The tool is marked destructive instead, and `security.destructive` (by default `confirm`) puts the package's own [confirmation](/guide/security) in front of it, when the action:

- asks for confirmation, with `requiresConfirmation()`;
- is coloured `danger`;
- decides either of those with a closure, such as `requiresConfirmation(fn (Order $record) => $record->total > 100)`, because the settings are read as given when the manifest compiles, with no record to ask the closure about;
- is a `DeleteAction`, `ForceDeleteAction`, `DetachAction` or `DissociateAction`;
- or cannot be read at all, in which case it is refused anyway.

An entry's `confirm` overrides this in either direction, and its `preview` puts the record's title and the fields it names in front of the person agreeing. The title is left out where the resource has a column or entry of that name that it hides from this person or that shows something else, and where `withhold` names it.

A preview field is the stored value: an amount kept in minor units reads `50000` where the panel's modal says "500.00 EGP". With `sources.filament.modal_in_confirmation` set to `true`, the confirmation also carries what the modal says. The action is mounted as its modal opens, for the record and as the caller, and a custom `modalHeading()` and the `modalDescription()` go into the confirmation as `heading` and `description`, and at the start of its text. Filament's own defaults, the action's label and its "Are you sure" line, are left out. Mounting runs the action's `mountUsing()` and form-filling hooks, as opening the modal does. The answers are then set in the form without running any `afterStateUpdated()`, since nobody has agreed yet to what a hook could do, so an answer that only a hook or a rule of the form refuses is refused once the person has agreed. An action this person may not run for this record is answered at that first call instead of a handle. An action, a create or an edit whose form has a time field is mounted for its confirmation whatever this setting says, only to name the zone each time is read in, as `time_zones`; the modal's words are still left out, and a form that fails to open leaves the confirmation as it was. A form that is sent a group, a list, or a field kept from agents is mounted as well, so that what no agent may send is refused before anyone is asked.

It is off by default because the heading and description are the application's own sentences: `withhold` and `redact` work on fields and cannot reach a sentence, so a heading that names a withheld field would carry it to the agent. Turn it on when the modals say only what the person running the action may read.

### Every change asks first

Only a destructive action asks by default. Set `sources.filament.confirm_changes` to `true` and every tool that changes something asks: a page's create and save, and every action, a relation manager's included. A list, a get and a list of related records never do.

```php
'filament' => [
    'enabled' => true,
    'expose' => 'all',
    'confirm_changes' => true,
    'actions' => [
        OrderResource::class => [
            'table:flag' => ['confirm' => false], // this one runs unasked
        ],
    ],
],
```

An entry or `#[McpAction]` that says `confirm` either way beats it, and a panel's [own entry](#a-panel-s-own-settings) may set it for that panel. The tools ask whatever `security.destructive` says, and are not marked destructive for it. A confirmation holds the agent back only as far as its client shows the preview to the person: see [the security model](/guide/security#destructive-calls-and-confirmation).

### The form comes from the action

The fields are read once, when the manifest compiles, from every field of the action's form, hidden ones included, since a field hidden until another is filled is still one the agent may need to send. One that a closure adds only once another answer or a file is there, such as the columns `ImportAction` asks to match when it does not know a file's headers, is not there to be read, and is no input. Validation rules become the fields' types and limits, the same way a form request's do. A toggle or checkbox is a boolean, a date picker a date, a select with fixed options an enum, a repeater a list of objects. A date picker's description gives an example of a date (`2027-01-04`), and its input's format is `date`. A time picker's gives an example of a time (`2027-01-04T09:30:00`, or `09:30` for a time alone), and the form reads it as a clock time in the zone Filament applies, ignoring any offset sent with it, so `09:00` for a form in `Africa/Cairo` is stored as `07:00` UTC in winter. The description names that zone only when the picker fixes it with `timezone('Africa/Cairo')`. A zone worked out per person or per record, by a `timezone()` closure or Filament's default (`FilamentTimezone`) set for the signed-in person, is not known while the manifest compiles, so the description says only that the panel applies one. The zone that applied for this person and record is then named in the answer, as `time_zones`, keyed by field, and in a confirmation of an action before it runs. A form built per record carries the same note for each such field in its `data` description. A field that is required only when shown is described as asked for under some conditions and is not marked required; Filament's own validation decides on the call. A `Hidden` field is not an argument, and keeps its default. Nor is a field the form disables for every record, itself or with a section around it, by `disabled()` or `disabledOn('edit')`, or only shows, by `readOnly()`: the form's own code still sets it. One that a closure disables or makes read-only for some records is an argument whose description says so. A page form is read through the page, so its own `form()` and the fields shown only when creating or only when editing resolve as they do there.

#### What an answer changes

A call changes the fields it sends and no other, as a person does who opens the form, changes a field and saves.

- **A group of fields**, such as a `Section` with `statePath('address')` or a translated name kept as `name.en` and `name.ar`, is opened at every level: `{"address": {"city": "Cairo"}}` changes the city and leaves the street as it is saved, or on a create page as its default. The same holds for the fields of a layout with `relationship()`, which are saved to the related record.
- **A value is what the form shows**, not what the database keeps. A price kept in cents and shown in pounds with `formatStateUsing()` is sent in pounds, and one that is not sent is saved as it was.
- **A list is replaced whole**, `[]` for none: a multiple select, a `CheckboxList`, a `TagsInput`, a `KeyValue`, a `Repeater` or a `Builder`. Each item starts with the defaults its fields have when a person adds one. An item of a `simple()` repeater is sent as the value alone, as it is read, or keyed by its field. `null` for a `Repeater` or a `Builder` that has items is refused, so a list is never emptied by the way.
- **What the form's buttons let a person do to a `Repeater` or a `Builder` is what an agent may do.** With `addable(false)`, `deletable(false)` or `reorderable(false)`, a list with more items, with fewer, or in another order is refused by name, and so is more of a block than its `maxItems()`. Items with no value [no agent fills](#fields-an-agent-never-fills) can come in another order, or behind a new one, all the same: each counts as typed over in its place, and the hooks of its fields run. The items that are there can still be changed, but a block of another type in the place of one is one deleted and one added. A closure that looks at the items holds an agent to how many there are, to the values in them that no agent fills and to the answers outside the list. It does not hold one to what a person could change in an item first: a toggle that locks one stops nobody, who would turn it off, press the button and turn it on again. A list inside another list's item is held to its own buttons only when it is known which saved item that is. The description of the list names the buttons that are not there, but for one a closure decides.
- **A `Repeater` with `relationship()`** makes the rows it is sent when the record has none yet. Once it has some, sending the list is refused by name, since its items carry no key and replacing them would delete the rows and make new ones, and the description of the list says so. Change those rows with the actions of a relation manager.
- **A field the form does not show** for this record and these answers is refused by name, since nobody could fill it in the panel. Send the answer that shows it in the same call, such as the toggle it depends on, in any order. One that is empty in a list's item is let through.
- **A name the form does not have**, a `Hidden` field, and a field that is disabled or read-only for this record and these answers are refused by name, at the top, in a group and in a list's items. A saved item can be sent with what it holds under such a name.
- **A value in an item under a name of `security.redact` or `security.withhold`** is refused too, though the list is sent as it was and the form has no such field. Leave it out.
- **A field that an answer brings into the form** is taken in the same call, and held to the same rules as one that was always there: a file, a [secret](#secret-fields) and a field [no agent fills](#fields-an-agent-never-fills) are refused by name. So is a list whose saved items hold one, since the items sent would take its place.
- **An answer the form already holds changes nothing**, as in a browser: it is let through for a field that is hidden or disabled, so what was read can be sent back, and its `afterStateUpdated()` does not run. The one exception is a field that another answer of the same call hides or disables: it is refused by name, since what it held would be lost.
- **An item of a list is sent whole.** A field of it that is left out is as on a new item, empty or its default, one of a group in it included: send `name.ar` with `name.en`.
- **What no agent fills in an item stays with that item**, such as a `Hidden` key or a price that is disabled, one that a value of the item itself closes included, and so does what the form has no field for, such as a reference an import wrote. The description of the list names those fields. Nothing else says which saved item one that is sent is, and it is never guessed:
  - One sent with such a value that no new item could have, its key for example, is the saved item that has it, renamed or moved as you like, and keeps the others it had.
  - One sent as it was read is that item, with those values or without them.
  - A value a person could have typed there, since another answer opens the field, says nothing of which one it is.
  - One that can be nothing else is it as well: in a list where nobody adds, deletes or moves an item, each is the one in its place.
- **A list that would lose such a value is refused by name.** That is when a saved item with values of its own is not in the list, and one that is could be it or a new one. Something else sent for such a value, `null` or what a new item starts with, loses it as leaving it out does. So every item that is there is sent as it was read, those values included, with the changes to its other fields, and a new item in the place of another takes two calls: one that leaves the old one out, and one that adds the new one. An agent can send only what it was shown, so let the tool that reads the record show those fields. A list whose items have no such values is never refused for this, and nor is one of a new record, or an item that an action's form makes up with its defaults.
- **Such a value is only ever its own item's.** One that no saved item has is refused, and so are values of two items in one, and the same item twice. A total no agent fills that a hook of the item works out is worked out again. What is sent for a field stands, though the hook of a later field of that item empties it.

#### Limits a closure sets

A limit written down is in the schema: `maxLength(50)`, `maxValue(1000)`, `required()`. One a closure works out, such as `maxValue(fn (Order $record) => $record->balance)`, is not, because the manifest compiles with no record and nobody signed in, and the answer for that would be wrong for everyone else. The closure is not asked; the field's description says "its limits depend on the record or the other answers", or "it can be required, depending on the record or the other answers", and Filament checks the real limit on the call. This covers `required`, the minimum and maximum length, value, date and number of items, `length`, `regex`, `in`, `enum`, and a rule or its condition given as a closure.

- A closure that asks only for `$operation`, such as `required(fn (string $operation) => $operation === 'create')`, is kept, since the tool's page answers it for every record.
- A date given as an object, such as `minDate(now())`, is left out too, since it is the day of the build. A date written as a string is kept.
- A closure that makes a `Rule::unique()` or a `Rule::exists()` is asked, only to say which of the two it is.

#### Choices worked out from earlier answers

A field's description is its label, then its helper text when that is plain text, then what the panel does with it, such as asking for it only under some conditions. A label or helper text that a closure works out from the record, such as `helperText(fn (Order $record) => "Remaining {$record->balance}")`, is left out, and so is an action's label or modal description, because the manifest compiles with no real record to say it of. A hint or a section heading written that way costs the action nothing either. An action that has no record in the panel, such as one in the header of the index page, is refused when its words need one, since its modal fails in a browser too. A labelled layout around fields of one object, such as a `Fieldset` holding `title.ar` and `title.en`, gives that object its label as a description. A multiple select, `CheckboxList` or `TagsInput` always describes its items as strings, with their choices when they are written down. A rule that cannot be said in the schema is put in plain words, never as a PHP class name: `Rule::unique()` as "it must not be taken already", `Rule::exists()` as "it must be an existing one", and a closure or any other rule object as "further checks run when it is sent". A rule that compares the field with another names the other by its label, never by the form's state path: `afterOrEqual('effective_from')` reads "it must be on or after Effective from", and `requiredIf('kind', 'paid')` reads "it is required when Kind is paid". A rule whose other field cannot be read is put as "further checks run when it is sent".

A `Select`, `Radio`, `CheckboxList` or `ToggleButtons` whose `options()` is a closure, such as the times a booking form offers for the day picked before them, has no list of choices to write into the tool. Such a tool takes one more argument, `options_for`, an enum of those fields, and each such field's description says so. A call that sends it runs no action and saves nothing: the form is filled with the other answers as a person fills it, each field's `afterStateUpdated()` included, and the answer is the field's choices for them, or none where the field, or a section or list around it, is hidden or disabled for those answers:

```json
{"options_for": "time", "options": [{"value": "09:00", "label": "Nine in the morning"}, {"value": "10:00", "label": "Ten in the morning"}]}
```

An option `disableOptionWhen()` refuses is left out. A field the form hides for those answers offers none. Any value that names no such field is refused with `MCP_BRIDGE_VALIDATION`, and nothing runs.

In a [form built per record](#forms-built-per-record), every `Select`, `Radio`, `CheckboxList` and `ToggleButtons` is asked this way, written down choices too, because the form writes down the record's own: a list of the record's payments is one the tool cannot know before the call. The field is named as the answers are, under `data`: `{"data": {"day": "mon"}, "options_for": "data.time"}`, and Filament builds the form for the real record first. A field of a repeater's items is named with `*` for the item, `slots.*.time`, and answered for each item the call sends, in order:

```json
{"options_for": "slots.*.time", "items": [
  {"path": "slots.0.time", "options": [{"value": "09:00", "label": "Nine in the morning"}]},
  {"path": "slots.1.time", "options": [{"value": "14:00", "label": "Two in the afternoon"}]}
]}
```

A call that sends no items gets an empty `items`. In a form built per record, the paths are named under `data` as well: `data.extras.0.kind`.

An `options_for` call is not confirmed and never spends or answers from an `idempotency_key`, since it changes nothing. The kill switch, the scopes and abilities, the rate limit (the tool's, which for an action is the write one) and the audit hold as for any call. When the answer to such a field is refused by Filament's validation, the error also lists the choices offered for the answers given, so the agent can pick one rather than guess again.

A select whose options come from a `relationship()` is not offered `options_for`: its choices are rows of the database, which an agent finds through a read tool for that resource and sends by key.

A select whose choices come only from `getSearchResultsUsing()`, with no `options()` and no relationship, is asked for with `options_for` and one more argument, `search`: the text typed into the panel's search box. The answer is what the panel shows for it, from the field's own `getSearchResults()` and cut to its `optionsLimit()`, in the same `options` shape. `search` is offered only on a tool with such a field, and a form field named `search` is then refused as one named `options_for` is. A multiple select's items are described as the key of one of those choices.

The record that `AttachAction` and `AssociateAction` ask for is found this way too, by name as a person finds it in the dropdown: `{"id": 7, "options_for": "recordId", "search": "ada"}` answers the records the dropdown would show, those already attached left out, and `recordId` takes the key of one. The search is not offered when the title it shows or a column it searches is [kept back](#what-is-kept-back), or when a closure decides them and anything is, and then an answer refused by validation does not list the choices either. The agent then needs the key from another tool, such as the related resource's list. A form with a field of its own named `search` keeps it and goes without this one.

#### Secret fields

Whatever an agent fills in passes through the company that runs it. An action, a create page or an edit page whose form has a field that would hand the agent a secret is refused, naming the field and why:

- a `TextInput` the form marks with `password()`, whatever it is called;
- a field `security.redact` names, such as `client_secret` or `api_token`;
- a field `security.withhold` names, itself or by a name above it: `address` names `address.city` too.

A name is matched as the whole path or its last segment, inside a `Repeater`, a `Builder` or a nested state path too. Under `expose = all` this keeps every create and edit form that sets a password from becoming a tool; `mcp-bridge:lint` reports such a refusal as an error when the action is listed and a warning when `all` found it.

To serve the action anyway, name the field in the entry's `accept_secrets`:

```php
'create:create' => ['accept_secrets' => ['password']],
```

The same check runs again on every call, against the form built for the record: a form built per record may grow a secret field the blank form had none of, and a manifest compiled before this check refuses the field until it is rebuilt. `accept_secrets` is read when called, so taking a name out of it takes effect at once.

The [audit trail](/guide/audit-and-events) writes `[redacted]` for the value of a field `accept_secrets` names, whatever the field is called, and for a secret the form refused, which an action that asks for a confirmation refuses before it asks. A call turned away before its form is built, by a scope or a rate limit, masks only what `accept_secrets` and `security.redact` name.

#### Fields an agent never fills

`withhold` keeps a field out of what an agent reads. To keep one out of what it writes as well, such as a meeting link only staff set, name it in `withhold_input`, on the action's entry or on the resource for every action of it:

```php
'resources' => [
    SessionTypeResource::class => ['withhold' => ['meeting_url'], 'withhold_input' => ['meeting_url']],
],
'actions' => [
    OrderResource::class => [
        'edit:save' => ['scopes' => ['orders:write'], 'abilities' => ['edit-orders'], 'withhold_input' => ['status']],
    ],
],
```

The action is still served, without the field:

- the field is not in the tool's input, nor in a [form built per record](#forms-built-per-record)'s `data`, and `options_for` refuses it;
- sent anyway, it is refused by name, at the top, under `data`, or in a list's items;
- the form keeps its own value: an edit keeps what is saved, a create takes the field's default;
- a field of a `Repeater`'s items is named with or without the `*`, as `slots.room` or `slots.*.room`, the one rule every source follows; the list itself is then left out of the input and refused when sent, whatever it holds, since its items carry no key and a list an agent sends would drop or move values it never saw onto other items. The form's other fields are still the agent's to fill, and the list keeps what is saved. A field of a group with its own state path, as `venue.door`, keeps its value when the agent sends the group, since it is found by name.

On a relation manager or a page that manages related records, the related resource's `withhold_input` applies as well, since the form makes that resource's records: the resource it names in `$relatedResource`, or else the panel's resource for its relationship's model. A field so named stops being a [secret](#secret-fields) the form asks for, since it is never asked.

A form with no record to fill the field from, a create page or a create button, cannot be submitted when it requires the field. Such an action is refused, naming the field; `mcp-bridge:lint` reports it as an error when the action is listed and a warning when `expose = all` found it. An action on a record is served, since the record may fill the field; one whose form does not fill it answers Filament's own validation error. `withhold_input` is read again on every call, so adding a name takes effect at once.

A file field is named the same way, and has to be for its form to be served, unless [agents may send files](#files) and the field can take one. Its record keeps the file it has:

```php
'edit:save' => ['scopes' => ['expenses:write'], 'abilities' => ['edit-expenses'], 'withhold_input' => ['receipt', 'lines.*.scan']],
```

A call saves neither the field's column nor what the field saves through a relationship, as `SpatieMediaLibraryFileUpload` does. In the panel, a stored path whose file is missing from the disk comes up as an empty field, and saving the form writes `null` over it; a call leaves the path in place, and hands it to the action's own code in `$data`. A hook of the form that clears the file, such as another field's `afterStateUpdated()`, does not clear it here either. A list with a file in its items is withheld whole, as any list with a withheld field is. On a form with no record, that list is also refused when it starts with an item (`defaultItems()` is 1 unless you change it) that requires an answer.

#### Files

A form's file fields are not inputs until you switch them on, for every panel or in [one panel's entry](#a-panel-s-own-settings):

```php
'filament' => [
    'files' => true,
],
```

`FileUpload`, `SpatieMediaLibraryFileUpload` and any other field built on Filament's `BaseFileUpload` then takes the `upload_id` of a file sent first, with [`upload_file` or an upload link](/guide/uploads). Under `expose = all` this also serves the forms that were refused only for asking for a file, so read the new list with `php artisan mcp-bridge:tools`.

- **The file is checked and stored by Filament**, as one a person uploads is: the field's types, size and number of files, its disk, directory, visibility and file names, and what it saves through a relationship. Livewire's own rule for uploads, 12 MB unless you change `temporary_file_upload.rules`, holds as well, and the input names the smaller limit.
- **A field of one file** takes the new file in place of the one that is there, and a `multiple()` field **adds** the files to the ones it has. An agent cannot remove a file: an empty value leaves the field as it is.
- **Only an upload's id is taken**, of a file this person sent. The path of a file that is on the disk already is refused.
- **What was not sent a file is left alone**, as a [withheld](#fields-an-agent-never-fills) one is. `withhold_input` keeps any one file field out while files are on.

A confirmation names each file with its name and size. Two kinds of field still take no file, and their form is served only when `withhold_input` names them: one inside a list, a `Repeater` or a `Builder`, since a list is replaced whole and would lose the files its items have, and one in a [form built per record](#forms-built-per-record). A page whose field is disabled or hidden for the record refuses the file by name.

#### Forms built per record

A form built per record, `schema(fn (Order $record) => [...])`, can ask different things of different records, so it takes its answers as one `data` object instead. Its description names the fields the form has for a record with nothing set. On the call, Filament builds the form for the real record, and the answers are held to that form with all of them in: a field it does not have, a `Hidden` one, a file and one filled from the signed-in user are each refused by name under `data.<field>`, as an unknown argument is refused everywhere else. An action of a table's row, or of a relation manager's, is built for a blank row the same way. A form that cannot be built for a blank record is refused with what stopped it, and under `expose = all` the lint warns of it. A field of it whose choices are worked out from earlier answers is asked for with [`options_for`](#choices-worked-out-from-earlier-answers) as `data.<field>`.

### What is refused, and why

| Refusal | Why |
| --- | --- |
| An entry that is not `<page>:<action>` or `<page>:<relationship>:<action>` | There is no way to tell which action is meant. |
| `<page>:<name>:<action>` on a page that manages related records, where `<name>` is not `table` | The page has one table, and its actions are `<page>:table:<action>`. |
| A page the resource does not have, or one other than `index`, `create`, `edit`, `view`, `table` or a page that manages related records | Only those pages are served. |
| `create:` anything but `create` | A create page offers only its own form. |
| A relation manager named on a page other than `edit` or `view`, or a relationship with no relation manager | Filament shows relation managers on those pages only. |
| An action the page or table does not offer at the top level | An action that only opens from inside another action's modal, or from a form field, has no place a person starts it from. |
| A bulk action | It runs on a selection of records, which an agent cannot make. |
| A button Filament turns into a link: one with its own `url()`; a create, edit or view button when the resource has that page (an edit button on the edit page and a view button on the view page excepted); and a relation manager's or related page's create, edit or view button when its related resource has that page. A button that is a `modal()`, keeps its click handler with `livewireClickHandlerEnabled()`, or is set to a model other than that resource's is not a link | Filament never runs a link on the server. List `create:create` or `edit:save` to serve the page's form; `get` reads what a view page shows. |
| A button that only shows something: no action closure, and its modal's submit turned off, such as a `ViewAction` | It changes nothing; `get` reads the record. |
| A wizard, in a modal or on a create or edit page | Its steps validate one at a time in the browser. |
| A form with a file upload that `withhold_input` does not name, while [files](#files) are off, or inside a list or a form built per record | No agent sends a file there. Name the field and the form is served [without it](#fields-an-agent-never-fills), unless a form with no record requires the file. |
| A form field named like the record key, the related key, the key of a [parent](#nested-resources), `confirm`, `idempotency_key`, `options_for`, or `search` where the tool offers it | The tool already takes an argument by that name. One that no agent fills, such as a `disabled()` one that shows the parent, asks for nothing and is left out. |
| A form field marked `password()`, or named by `security.redact` or `security.withhold`, that the entry's `accept_secrets` does not name | An agent's answers pass through the company that runs it. See [secret fields](#secret-fields). |
| A form with no record whose required field `withhold_input` names, or one a closure requires of a blank record or fails to say | Nothing would ever fill the field, so the form could never be submitted. See [fields an agent never fills](#fields-an-agent-never-fills). |
| A panel with tenancy whose entry does not switch it on | The records belong to a tenant nothing names. See [a panel with tenancy](#a-panel-with-tenancy). |
| A Filament or Livewire that lacks a member running an action relies on | Running it half way is worse than not running it. The refusal names the member and the installed versions, and no setting changes it: see [Filament versions](#filament-versions). |

`mcp-bridge:lint` reports each of these as an error, because listing the action is what asked for it.

A modal that offers further actions in its footer, such as a create modal's "Create and create another", is served: the tool is its own submit button, and the footer's other buttons are not tools.

### Filament versions

Filament offers no public way to run an action outside a Livewire request, so the source relies on a handful of Livewire and Filament members that are public but undocumented, and a few that are protected. They are listed in one place, `FilamentActionRunner::CONTRACT`, and the package's tests pin each by name, visibility and parameter names. Where the installed release lacks one, because it is older than the tested versions or because an upgrade removed it, actions and lists of related records are refused when the manifest compiles, and every other list is served without `search`, `sort`, `tab` and `filter`. `mcp-bridge:doctor` fails and `mcp-bridge:lint` reports `MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED`, each naming the missing member, the installed versions and what to update. A manifest compiled before the upgrade answers `MCP_BRIDGE_SERVER_ERROR` naming the missing member and the installed versions rather than running.

Tested from Filament 5.12.1 with Livewire 4.4.14 to the newest 5.x Composer allows, as [getting started](/guide/getting-started#what-it-is-tested-against) lists. The [Filament 5.12 findings](#filament-5-12-findings) below say what a run relies on in that release.

### What a call does not do

The panel's middleware does not run, as for a read: multi-factor authentication and `authMiddleware()` are not asked, and email verification is checked as described under [how it runs](#how-it-runs). An action that reads its `$arguments`, which only the browser passes when it opens one, gets none.

### Filament 5.12 findings

What a run relies on, checked against Filament 5.12.6 and Livewire 4.4.13. Every member named here is in `FilamentActionRunner::CONTRACT`, and the tests fail by name if a release drops one.

- **Mounting.** A page is made with `LivewireManager::new()` and mounted with Livewire's `mount` lifecycle hook, never rendered. Mount runs the page's own access check: `ListRecords` asks `canViewAny()`, `CreateRecord` `canCreate()`, `EditRecord` `canEdit()` and `ViewRecord` `canView()`. A relation manager is made the same way, with its locked `ownerRecord` and `pageClass` set as the page sets them when it renders one, after the owner page itself has mounted.
- **Resolving an action.** A header action resolves from the page's `mountedActions` with no context; a table record action, on the list page or a relation manager, with `table: true` and the record's key, which Filament finds through the table's own query. From 5.12, resolving the mounted actions throws when one is disabled or not authorised for the signed-in person, and `callMountedAction()` does nothing for one that is not available, so the runner asks `isAuthorized()` and `isDisabled()` first and answers `MCP_BRIDGE_FORBIDDEN` rather than a failure to resolve. Reading an action at compile time mounts none, so it needs nobody signed in.
- **Page forms and relation managers.** `CreateRecord::create()`, `EditRecord::save()`, a relation manager's locked `$ownerRecord` and `$pageClass`, its static `canViewForRecord()` and `getRelationshipName()`, and `RelationGroup::getManagers()` for a group of them. A relation manager's and a `ManageRelatedRecords` page's `getRelatedResource()`, to tell an action that links to that resource's page.
- **Pages that manage related records.** `ManageRelatedRecords` mounts with the owner's key and finds the owner through the resource, as an edit page does; the runner then asks its static `canAccess()` with the owner, reads its `$record`, `getRelationship()` and static `getRelationshipName()`, and resolves its table's actions as a relation manager's are.
- **Related records.** The owner page's `getRelationManagers()` says which managers it shows this person, a `RelationManagerConfiguration`'s `getProperties()` what each is given, and the rows come from the same members as any list's, below. A table with `allowDuplicates()` (`Table::hasPivotRecordKeys()`) keys its rows by the link: the protected `applyPivotRecordKeyToTableQuery()` selects that key, and the protected `hydratePivotRelationForTableRecords()` puts the link on each row, as the table does before it draws one.
- **Links.** `CanOpenUrl::getUrl()` gives an action the URL of its own `url()`, or of the component's `getDefaultActionUrl()`, and none when it is a `modal()`; `InteractsWithActions` never mounts an action whose URL is filled unless `isLivewireClickHandlerEnabled()`. The source reads the same settings (`$url`, `$hasModal`, `$isLivewireClickHandlerEnabled`, and `getModel()`) and the same rule, never the URL itself, which needs a record and the panel's routes. A view button is told by `getActionFunction()` and `$modalSubmitAction`.
- **Answers.** `Component::state()` gives a field a list or an object, as `$set()` in a form's hook does, and `rawState()` any other value, as it was sent. Neither hydrates the form again, which would run `formatStateUsing()` on a value it has formatted and load a relationship over the answer. A list's items are keyed with `generateUuid()` and filled with their defaults by `Schema::fill()`, as the list's own button adds one, and `updatedInteractsWithSchemas()` fires the hooks. `Schema::clearCachedChildSchemas()` then builds the fields again for the answers.
- **Choices in a list's items.** A repeater's items are read through `Repeater::getItems()`, each a schema with its own `getStatePath()`, since the outer form's flat fields do not reach into them.
- **Finding what a panel offers**, under `expose = all`: a page's `getCachedHeaderActions()` once `bootedInteractsWithActions()` has cached them, the list table's `getRecordActions()`, and a relation manager's or related page's table's `getHeaderActions()` and `getRecordActions()`, with each `ActionGroup` read through `getFlatActions()`. Only definitions are read: no visibility or authorisation closure is asked, since nobody is signed in.
- **Order of a run.** `callBeforeFormFilled()`, `mount()` (which runs `fillForm()` and the defaults), `callAfterFormFilled()`, the answers, then `callMountedAction()`, which validates and runs `before()`, `action()` and `after()`. `ActionCalled` fires only when the action ran to its end, which is how a run tells success from a halt, a cancel and a validation failure alike.
- **Page forms.** `CreateRecord::create()` and `EditRecord::save()` catch a `Halt` themselves, so success is the `RecordSaved` event for this page. Their form's state is at `data`.
- **Who sees a field.** A column's `isHidden()` asks its own closures and its layouts', of the record a clone of it is given with `record()`, and `isToggledHidden()` reads the page's column manager. A table with a layout (`hasColumnsLayout()`) asks per record and has no manager; one without draws every row from the header's answer. An infolist's schema is set up as `ViewRecord::defaultInfolist()` does, or with the `view` operation a table's view action has, and `RepeatableEntry::getItems()` gives each item's schema with its record. `ViewRecord::mount()` asks the visibility of the infolist's outermost components itself, so one that throws there stops the page from opening.
- **Lists.** The list page's `tableFilters`, `tableSearch`, `tableSort` (`column:direction`) and `activeTab` are set as a person sets them, and the records come from `getFilteredSortedTableQuery()`. `getFilters()` without hidden ones, `getSortableVisibleColumn()` and a tab's `isHidden()` say what this person is offered.
