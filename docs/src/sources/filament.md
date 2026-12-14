# Filament resources

A Filament source turns a Filament resource into two read tools: a list of its records and one record by its key. An agent gets what the same person would see in the panel, through the resource's own query, its own policy checks and the panel's own guard, because those are where the application already decided who sees what.

The tools are `filament_list_<models>` and `filament_get_<model>`: `filament_list_tickets` and `filament_get_ticket` for a resource over a `Ticket` model. The `filament_` prefix comes from [`naming.source_prefixes`](/concepts/naming#source-prefixes), so these tools never want the names of a route or a model tool over the same model.

## What it exposes

For each configured resource, two tools:

| Tool | Reads | Fields | Authorised by |
| --- | --- | --- | --- |
| `list` | `Resource::getEloquentQuery()`, a page at a time | The table's columns | `Resource::canViewAny()` |
| `get` | `Resource::resolveRecordRouteBinding()`, which goes through the same query | The infolist's entries, or the table's columns when the resource has no infolist | `Resource::canView($record)` |

Both are read-only. Nothing creates, edits or deletes a record, and no Filament action runs.

A record the resource's query does not return is not found, with the same answer as a record that does not exist: an agent cannot tell an archived or out-of-scope record from a missing one.

## What it needs to be opted in

The source is off by default, and needs `filament/filament` `^5.0`. Without Filament it is not registered and compiles to no tools; `mcp-bridge:doctor` says so when the source is on.

A resource carries no attribute of this package's, so, as for an [OpenAPI document](/sources/openapi), opting in and authority are configuration. Each resource is listed under `sources.filament.resources` with the `scopes` and `abilities` a caller needs, and a resource listed without both is refused like any other non-HTTP candidate, with "needs both #[McpScope] and #[McpAbility]". The gate checks both when listing tools and again on every call, as for every source; the [security page](/guide/security) has the full rule.

A resource is also refused when:

| Refusal | Why |
| --- | --- |
| The class is not a Filament resource | There is nothing to read. |
| The panel is not registered, or no panel is the default | The panel decides the guard and the current panel the resource's code reads. |
| The resource is not registered on that panel | A resource the panel does not serve is not the panel's to show. |
| The panel has tenancy | Filament scopes a tenant's records with a global scope that only filters once a request has named the tenant. A tool call names none, so served it would list every tenant's records. |
| No field can be read without a request | A tool with no fields would answer nothing. The refusal lists what was left out and why. |

`mcp-bridge:tools --refused` lists these with their reasons.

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
| `scopes`, `abilities` | The authority a caller of this application needs. Required. |
| `panel` | The panel this resource is read through. Defaults to `sources.filament.panel`, and to Filament's default panel when that is `null`. |

## The fields come from the resource

The fields are read once, when the manifest compiles, and stored as names: no Filament object and no closure reaches the manifest. A column or entry is a field when the source can decide, with nobody signed in, that every person who sees the page sees it.

| A column or entry that is | Is |
| --- | --- |
| Plain: `TextColumn::make('title')`, `TextEntry::make('author.name')` | A field, read by name |
| Hidden outright: `->hidden()`, `->visible(false)` | Left out |
| Shown or hidden per request: `->hidden(fn () => ...)`, `->visible(fn () => ...)`, `hiddenOn()`, `visibleOn()`, `hiddenJs()`, `visibleJs()` | Left out |
| Inside a layout component that is hidden, or hidden per request, in the table (`Split`, `Stack`, `Panel`) or the infolist (`Section`, `Grid`, `Tabs`, ...) | Left out with it |
| Inside an infolist layout component that reads another record or state path: `Group::make()->relationship('author')`, `->statePath(...)` | Left out, since its names are no longer paths on this record |
| Computed by a closure: `->state(fn () => ...)`, `->getStateUsing(...)` | Left out |
| An aggregate the table adds to its own query: `->counts()`, `->exists()`, `->avg()`, `->max()`, `->min()`, `->sum()` | Left out |
| Toggled hidden by default: `->toggleable(isToggledHiddenByDefault: true)` | A field, since the person can show it |
| A repeatable entry: `RepeatableEntry::make('replies')->schema([TextEntry::make('body')])` | The field `replies.body`, a list with one value per related record |
| Named after a relation itself: `TextEntry::make('author')` | A field that is always empty, because its value would be the whole related record |

::: warning A boolean decided while the table is built is decided once, for everyone
`->hidden(auth()->user()?->is_intern ?? false)` passes Filament a plain boolean, worked out when `table()` runs. The source reads the table when the manifest compiles, with nobody signed in, so it sees whatever that expression gave for nobody and keeps it for every caller. It cannot tell such a boolean from a fixed one. Write a visibility that depends on the person as a closure, `->hidden(fn (): bool => auth()->user()?->is_intern ?? false)`, and the field is left out of the tool instead.
:::

The record's key is always the first field, so every row of a list carries what `get` takes. `mcp-bridge:lint` names every field it left out, and why, as `MCP_BRIDGE_LINT_FIELDS_OMITTED`. To expose a field that was left out, give it a fixed visibility and a plain attribute.

A field is the raw value of the attribute or relation it names, not what the column renders: `formatStateUsing()`, `money()`, `date()` and the like are presentation, and the agent gets the value underneath. A model's `$hidden` and `$visible` are respected at every step of a dotted name, so `secret` in `$hidden` is never sent however the table lists it. Hiding a value by formatting it is not a way to keep it from an agent; `$hidden` and the policy are.

The relations the fields walk through are eager loaded with the page, so a list is not one query per row and an application that forbids lazy loading still answers.

## How it runs

A call runs as the token's owner, with the panel made current (`Filament::setCurrentPanel()`) and the actor set on the panel's own guard as well as the default one. Filament asks its questions of the panel's guard, and inside an MCP request the default guard is the package's token guard, so without this every check would see nobody and deny. Both guards and the current panel are put back when the call ends, whatever it answered.

Before anything is read, the actor must be let into the panel, as Filament's own `Authenticate` middleware asks, which a tool call never passes through. The panel's other middleware does not run either: email verification, multi-factor authentication and anything added with `authMiddleware()` are not asked, so a person a panel would stop at one of those still gets an answer here if the checks below pass.

- The actor must be an instance of the model the panel guard's user provider signs in. A token owner from another table is refused, rather than having the panel's policies asked about someone who happens to share an id.
- A `FilamentUser` must pass `canAccessPanel($panel)`. Any other user is let in only in the `local` environment, as Filament does.

Then, as every page of a resource does on mount, the call asks `Resource::canAccess()`, which is `canViewAny()` unless the resource overrides it. After that `list` asks `canViewAny()` and `get` asks `canView($record)`, and a denial answers `MCP_BRIDGE_FORBIDDEN`. A resource with no policy for the operation is allowed, because that is what Filament does; write the policy method if the panel should refuse.

`list` returns the records in the resource query's own order, or by key when the query sets none, so that pages do not overlap. It takes `page` and `per_page`, as a [model list](/sources/model) does: `per_page` is capped at `output.max_items` (`25`) and defaults to `15`. The answer carries `current_page`, `per_page` and `total` under `pagination`. `get` takes the resource's record route key, which is the model's route key unless the resource sets `$recordRouteKeyName`.

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.filament.enabled` | `false` | Switch the source on. |
| `sources.filament.panel` | `null` | The panel every resource is read through unless its own entry names one. `null` is Filament's default panel. |
| `sources.filament.resources` | `[]` | Resource classes, each with its `scopes`, `abilities` and optional `panel`. |

The shipped `ops` server lists `filament` among its sources, so these tools land on `/mcp/ops`, behind `auth:mcp-bridge`. Set `sources.filament.server` to place them elsewhere; the full order is in [where a tool lands](/guide/servers-and-modules#where-a-tool-lands).
