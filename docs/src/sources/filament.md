# Filament resources

Serve a Filament resource to agents as two read tools, `filament_list_tickets` and `filament_get_ticket` for a resource over a `Ticket` model. An agent gets what the same person would see in the panel: a call goes through the resource's own query, its policy checks and the panel's guard.

| To serve | Read |
| --- | --- |
| A resource's list and its records | This page |
| The table of a relation manager or a related page, or a resource nested under another | [Related records](/sources/filament-related-records) |
| A button, or the create and edit pages | [Actions](/sources/filament-actions) |
| A form's lists, secrets, files and choices | [Forms](/sources/filament-forms) |
| A whole panel, several panels, or one with tenancy | [Panels](/sources/filament-panels) |

## Declare a resource

Switch the source on and name the panel. It is off by default and needs `filament/filament` `^5.0`.

```php
// config/mcp-bridge.php
'sources' => [
    'filament' => ['enabled' => true, 'panel' => 'admin'],
],
```

Then declare the resource, on its class or in configuration:

::: code-group

```php [On the resource]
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

```php [In configuration]
// config/mcp-bridge.php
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

:::

```php
// A gate ability the token's owner must pass, beside the resource's own policy.
Gate::define('view-tickets', fn (User $user): bool => $user->is_staff);
```

The agent now has both tools on the `ops` server, at `/mcp/ops`. A resource without a scope **and** an ability is refused, and both are checked when tools are listed and on every call. To declare every resource of a panel at once, [serve the whole panel](/sources/filament-panels#serve-the-whole-panel).

| Tool | Reads | Fields | Authorised by |
| --- | --- | --- | --- |
| `filament_list_<models>` | The query the list page's table runs for this person, a page at a time: `getTableQuery()`, every `modifyQueryUsing()` scope, and the table's filters, search, sort and active tab | The table's columns | `Resource::canViewAny()` |
| `filament_get_<model>` | One record, found as its own page finds it: `Resource::resolveRecordRouteBinding()`, through `getEloquentQuery()`. A resource with no view or edit page also asks the table's query | The infolist's entries, or the table's columns when there is no infolist | `Resource::canView($record)` |

Both only read. What changes a record is an [action](/sources/filament-actions), and what a relation manager shows is a [list of its own](/sources/filament-related-records).

A record the query hides, a missing one and a malformed key all get the same answer, not found.

## Settings of a resource

| To | On the resource | In its entry |
| --- | --- | --- |
| Serve it | `#[McpTool]` | The entry itself, under `resources` |
| Say who may call it | `#[McpScope('tickets:read')]` and `#[McpAbility('view-tickets')]`, one or more of each | `scopes`, `abilities` |
| Keep fields out of every answer | `#[McpOutput(withhold: ['customer.address'])]` | `withhold` |
| Keep form fields out of every action's input | `#[McpParam('meeting_url', withhold: true)]`, one per field | `withhold_input` |
| Ask for a [confirmation](/guide/security#destructive-calls-and-confirmation) | `#[McpConfirm]` | `confirm`, `true` or `false` |
| Limit its calls | `#[McpRateLimit(30)]`, or `#[McpRateLimit(10, perMinutes: 5)]` | `rate_limit`, such as `30/minute` |
| Put its tools in a [group](/guide/servers-and-modules#where-a-tool-lands) | `#[McpGroup('support')]` | None: a [panel's entry](/sources/filament-panels#settings-of-one-panel) has `group` |
| Never serve it, its actions or its [related records](/sources/filament-related-records) | `#[McpIgnore]` | `exclude`, `true` |
| Serve an action of it | `#[McpAction('edit:refund', ...)]` | An entry under [`actions`](/sources/filament-actions#declare-an-action) |
| Choose its panel | None | `panel`, an id or a list of them |
| Name record fields in a confirmation | None | `preview`: fields `get` shows and nothing withholds |

`withhold` takes a field as the table or infolist names it (`customer.address`), a name above it (`customer`, for all of a customer's fields), or a key inside a field's value (`meta.internal`). It holds for the list, the get, every confirmation and every answer of this resource's tools. The record's key cannot be withheld, since `get` takes it. [`security.withhold`](/guide/audit-and-events) applies on top, to every tool.

`panel` and `preview` exist in configuration only. A resource declares itself only on a panel `sources.filament.panel` names; one read through any other panel needs an entry naming that `panel`, and its attributes still apply.

### When both are there

An entry adds to the attributes and never takes one away:

- either place switches the resource off;
- either place asks for a confirmation, so `'confirm' => false` turns off only one the package infers;
- `scopes`, `abilities`, `withhold`, `withhold_input` and `preview` add up;
- the entry's `rate_limit` wins.

Rebuild the manifest after changing either one. `mcp-bridge:lint` reports an attribute that nothing reads, such as `#[McpTimeout]` or `#[McpTool(description: ...)]`, as `MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE`: these tools name and describe themselves.

### What is refused

`mcp-bridge:tools --refused` lists what was not served, with the reason:

| Refused | Because |
| --- | --- |
| A class that is not a Filament resource | There is nothing to read. |
| A panel that is not registered, or no default panel | The panel decides the guard. |
| A resource its panel does not register | It is not the panel's to show. |
| A [panel with tenancy](/sources/filament-panels#a-panel-with-tenancy) whose entry does not switch it on | Nothing would name the tenant, and the tool would list every tenant's records. |
| A resource with no field that can be read without a request | The tool would answer nothing. |
| A list, or a `get` with no view or edit page, where there is no list page | The table decides which records the panel shows. |
| A resource that throws while it is read | See [compiling with nobody signed in](/sources/filament-panels#compiling-with-nobody-signed-in). |

## The fields come from the resource

Fields are read from the table and the infolist when the manifest compiles, and stored as names. An agent gets the **stored value** of the attribute a column names, not what the column renders: `formatStateUsing()`, `money()` and `date()` are left behind. So formatting a value never hides it. `$hidden` on the model does, at every step of a dotted name.

| A column or entry that is | Is |
| --- | --- |
| Plain: `TextColumn::make('title')`, `TextEntry::make('author.name')` | A field |
| Shown or hidden by a closure: `hidden(fn () => ...)`, `visible(fn () => ...)`, `hiddenOn()`, `visibleOn()` | A field, for [whoever is shown it](#who-sees-a-field) |
| `toggleable(isToggledHiddenByDefault: true)` | A field a list returns [when asked for it](#filter-sort-and-choose-columns) |
| `RepeatableEntry::make('replies')->schema([TextEntry::make('body')])` | The field `replies.body`, one value per item: a related record, or an item of a list kept in a column |
| Inside an infolist layout with `relationship('author')` | A field through that relationship, `author.name` |
| Named after a relation itself: `TextEntry::make('author')` | A field that is always empty: its value would be the whole related record |
| Hidden outright: `hidden()`, `visible(false)`, or inside a layout that is | Left out |
| Shown or hidden by JavaScript: `hiddenJs()`, `visibleJs()`, or inside such a layout | Left out: only a browser can decide it |
| Computed: `state(fn () => ...)`, `getStateUsing()` | Left out |
| Built for the record: inside a section or a `RepeatableEntry` with `schema(fn (Order $record) => [...])` | Left out: there is no record when the manifest compiles |
| An aggregate: `counts()`, `exists()`, `avg()`, `max()`, `min()`, `sum()` | Left out |
| Inside an infolist layout with a `statePath()` of its own | Left out: its names are no longer paths on this record |
| An image: `ImageColumn`, `ImageEntry` and what is built on them | Left out, so an image's address never reaches an agent |

To serve a field that was left out, give it a plain attribute, with a closure where only some people may see it. `mcp-bridge:lint` names each one and why, as `MCP_BRIDGE_LINT_FIELDS_OMITTED`.

The record's key is always the first field, so every row carries what `get` takes: the model's route key, unless the resource sets `$recordRouteKeyName`. Relations the fields walk through are eager loaded.

### Who sees a field

Visibility is asked on every call, as the person calling, and never stored. A field they are not shown is absent from the answer and from a confirmation's `preview`.

| Decided by | Asked |
| --- | --- |
| The person: `visible(fn () => auth()->user()->is_lead)` | On every call |
| The record: `hidden(fn (Order $record) => $record->sealed)` | For the record of a `get`, and for each row of a list. A table's header is drawn with no record, so a column's closure takes `?Order $record`, and a column hidden there is hidden on every row |
| The page: `hiddenOn()`, `visibleOn()`, `fn ($livewire) => ...` | Of the view page for an infolist, and otherwise of the list page |
| A layout around it | With the field, which is shown only when all of them are |
| An item of a `RepeatableEntry` | For each item. A hidden one is `null` in place, so `replies.body` and `replies.author` still line up |

- **Write visibility as a closure.** `hidden(auth()->user()?->is_intern ?? false)` is worked out with nobody signed in when the manifest compiles, and one that hides the field there hides it from everyone.
- **A closure that throws hides the field**, and the exception is reported. When the view page itself does not open, `get` answers with the fields no closure decides.
- **Two entries of one name**, such as a value for some people and a mask for the rest: the field is shown where the one that reads the attribute is.
- **Values come from the record the page holds**, so a count that `resolveRecord()` adds with `loadCount()` is answered as the panel shows it. A model's `$hidden` is never sent, even where the page calls `makeVisible()`.
- **An absent field may also be an empty one**: [`output.drop_nulls`](/reference/configuration) removes `null` values by default.

To keep a field from agents that a person sees in the panel, name it in `withhold`, which no closure overrides.

## Filter, sort and choose columns

A list takes what the table offers a person, read from it when the manifest compiles:

| Input | Offered when | Takes |
| --- | --- | --- |
| `page`, `per_page` | Always | `per_page` is `15` by default and at most `output.max_items` (`25`) |
| `fields` | Always | The columns to return. The record's key comes with every row |
| `search` | The table has a search box | Text, searched as the search box searches it |
| `sort` | A column is `sortable()` | A column's name, or `-` and the name for descending: `-created_at` |
| `tab` | The list page has `getTabs()` | One tab's key |
| `filter.<name>` | The table has filters | The value of a filter with one field, such as `filter.status`; a boolean for a `TernaryFilter`. One with several takes each by name: `filter.created.from` |

```json
{"filter": {"status": "open", "created": {"from": "2027-01-01"}}, "sort": "-created_at", "fields": ["title", "status"]}
```

- **Defaults apply**, as on the page: a filter's default, the default sort and the default tab. `null` for a filter, or `false` for a toggle, clears its default.
- **Without `fields`**, a list returns the columns the table shows by default. Naming a few also keeps a wide table from filling the agent's context.
- **What this person may not use is refused by name**, with `MCP_BRIDGE_VALIDATION`: a filter, column or tab that is hidden from them. A list never ignores an input in silence.
- **The order is stable**: the key comes last in every sort, so a row never lands on two pages. The answer carries `current_page`, `per_page` and `total` under `pagination`.

| Not offered | Why |
| --- | --- |
| A sort or filter on a field that `withhold`, `security.withhold`, `security.redact` or the model's `$hidden` keeps back, and `search` where the table searches one | It would answer the hidden value a row at a time. What counts is the column compared, such as `salary` in `sortable(['salary'])` |
| The options of a `SelectFilter` a closure or a relationship works out | They are not known when the manifest compiles. One with `relationship()` takes the related record's key, which the agent finds through that resource's list |
| A `SelectFilter` with `relationship()` whose relation, title or foreign key is withheld | The same reason as a withheld field |
| A `QueryBuilder` filter, and one whose form has no field an agent can fill | It is not one input |
| A sort on a column toggled hidden by default | Filament does not apply it |
| A tab, a filter or a sort that cannot be read without a request | That input alone is left out, never the list |

What a closure of the table compares, such as `sortable(query: ...)` or a filter's `query()`, cannot be read. Name that column or filter in `withhold` as well when it compares a hidden field.

Choices written in the code are those of the day the manifest was built: rebuild it when they follow the date, or give them as a closure.

## What a call checks

A call runs as the token's owner, with the panel current and its guard the default one, so `auth()`, `Gate` and `Filament::auth()` all see that person. Everything is put back when the call ends. Before anything is read:

1. The person must be an instance of the model the panel's guard signs in. An owner from another table is refused.
2. A `FilamentUser` must pass `canAccessPanel($panel)`. Any other user is let in only in the `local` environment, as in Filament.
3. When the panel requires email verification, a user that implements `MustVerifyEmail` must be verified.
4. `Resource::canAccess()` is asked, and then `canViewAny()` for a list or `canView($record)` for a get. A no is `MCP_BRIDGE_FORBIDDEN`.

::: warning What is not asked
The panel's middleware does not run, `authMiddleware()` included: somebody it would stop still gets an answer if the checks above pass. Multi-factor authentication is not asked either, since a token is its own credential. And a resource with no policy method for an operation is allowed, because that is what Filament does.
:::

## Related records

The table of a relation manager is a tool of its own, declared on the relation manager. See [related records](/sources/filament-related-records).

## Actions

A button, a create page or an edit page is a tool of its own, declared with `#[McpAction]`, on the resource or on the class that has the button. See [actions](/sources/filament-actions).

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.filament.enabled` | `false` | Switches the source on. |
| `sources.filament.panel` | `null` | The panel resources are read through, or [a list of them](/sources/filament-panels#several-panels). `null` is Filament's default panel. |
| `sources.filament.panel_names` | `[]` | What a description calls a panel, by its id: `['admin' => 'the back office']`. Otherwise it is "the `admin` panel". |
| `sources.filament.expose`, `authority`, `scopes` | `'listed'`, `'policy'`, none | [Serve the whole panel](/sources/filament-panels#serve-the-whole-panel). |
| `sources.filament.resources` | `[]` | Resources, with the settings above. |
| `sources.filament.relations` | `[]` | [Lists of related records](/sources/filament-related-records). |
| `sources.filament.actions` | `[]` | [Actions](/sources/filament-actions). |
| `sources.filament.rate_limit` | `null` | A limit for every Filament tool with none of its own: `30/minute`, or `['read' => '60/minute', 'write' => '10/minute']`. |
| `sources.filament.confirm_changes` | `false` | [Every change asks first](/sources/filament-actions#every-change-asks-first). |
| `sources.filament.files` | `false` | [File fields](/sources/filament-forms#files) take a file sent first. |
| `sources.filament.read_forms` | `false` | Agents may [read what a form holds](/sources/filament-forms#read-a-form), by the tool that changes it. |
| `sources.filament.modal_in_confirmation` | `false` | A confirmation also says [what the modal says](/sources/filament-actions#what-the-confirmation-shows). |
| `sources.filament.server` | None | The server these tools land on. The shipped `ops` server takes them otherwise: see [where a tool lands](/guide/servers-and-modules#where-a-tool-lands). |

The tools' `filament_` prefix is [`naming.source_prefixes`](/concepts/naming#source-prefixes), so they never want a route's or a model's name.

## Filament versions

Tested from Filament 5.12.4 with Livewire 4.4.14 to the newest 5.x Composer allows, as [getting started](/guide/getting-started#what-it-is-tested-against) lists. Filament 5.12.1 to 5.12.3 refuses a number in a text field, in the panel and from an agent alike.

Filament has no public way to run an action outside a browser's request, so the source relies on members of Filament and Livewire that the package's tests pin by name. When the installed release lacks one:

- actions and lists of related records are refused when the manifest compiles;
- every other list is served without `search`, `sort`, `tab` and `filter`;
- `mcp-bridge:doctor` fails and `mcp-bridge:lint` reports `MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED`, each naming the missing member and what to update;
- a manifest compiled before the upgrade answers `MCP_BRIDGE_SERVER_ERROR`, and runs nothing.

Without Filament installed the source compiles to no tools, and `mcp-bridge:doctor` says so.
