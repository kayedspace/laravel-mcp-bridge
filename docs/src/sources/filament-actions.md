# Filament actions

Serve a button, a create page or an edit page as a tool. `filament_refund_order` takes the order's `id` and the fields of the refund's form, and runs the action as its modal would: its form filled and validated, its `authorize()` and `visible()` asked, its `before()` and `after()` hooks run, and its notifications sent back.

## Declare an action

With one `#[McpAction]` per action, on the **class that has the button** or on the **resource class**, or in configuration:

::: code-group

```php [Beside the button]
use KayedSpace\McpBridge\Attributes\McpAction;

#[McpAction('refund', scopes: ['orders:write'], abilities: ['refund-orders'], confirm: true)]
#[McpAction('save', scopes: ['orders:write'], abilities: ['edit-orders'])]
class EditOrder extends EditRecord
{
    // ...
}

#[McpAction('create', scopes: ['notes:write'], abilities: ['write-notes'])]
#[McpAction('detach', exclude: true)]
class NotesRelationManager extends RelationManager
{
    // ...
}
```

```php [On the resource]
use KayedSpace\McpBridge\Attributes\McpAction;

#[McpAction('edit:refund', scopes: ['orders:write'], abilities: ['refund-orders'], confirm: true)]
#[McpAction('table:rename', scopes: ['orders:write'], abilities: ['rename-orders'], confirm: true, preview: ['title'])]
#[McpAction('create:create', scopes: ['orders:write'], abilities: ['create-orders'])]
#[McpAction(['view:approve', 'notes:table:detach'], exclude: true)]
class OrderResource extends Resource
{
    // ...
}
```

```php [In configuration]
// config/mcp-bridge.php
'filament' => [
    'enabled' => true,
    'panel' => 'admin',
    'actions' => [
        App\Filament\Resources\OrderResource::class => [
            'edit:refund' => ['scopes' => ['orders:write'], 'abilities' => ['refund-orders'], 'confirm' => true],
            'table:rename' => ['scopes' => ['orders:write'], 'abilities' => ['rename-orders'], 'confirm' => true, 'preview' => ['title']],
            'create:create' => ['scopes' => ['orders:write'], 'abilities' => ['create-orders']],
            'view:approve' => ['exclude' => true],
            'notes:table:detach' => ['exclude' => true],
        ],
    ],
],
```

:::

On the resource, and in configuration, the key names [where a person clicks](#the-key-names-where-a-person-clicks). Beside the button it leaves out what the class says already:

| On | Write | For |
| --- | --- | --- |
| A page | `refund`, `save`, `create` | `edit:refund`, `edit:save`, `create:create` |
| The list page | `table:archive` | `table:archive`, a record action of its table |
| A page that manages related records | `table:attach` | `<page>:table:attach`, an action of its table |
| A relation manager | `close` | `edit:<relationship>:close`, or `view:` where the resource has no edit page |

- **A shared relation manager serves the action on every resource that uses it**, on a panel `sources.filament.panel` names. To leave one out, exclude it on that resource: `#[McpAction('edit:notes:create', exclude: true)]`. A resource that is itself excluded serves none.
- **Where two relation managers show one relationship**, the first one's actions are served, and run only for a person the page shows that one to.
- **A relation manager's action is served from the edit page** where the resource has one. Write the whole key, `view:notes:close`, to serve it from the view page, as for a manager the edit page does not show. The whole key works on a page too.
- **Any other attribute on a list, create, view or edit page does nothing.** Say it in the `#[McpAction]`; `mcp-bridge:lint` reports one that stands beside it.
- **Its `#[McpScope]` and `#[McpAbility]` are its [list's](/sources/filament-related-records)**, never an action's.
- **An action class several tables share takes no attribute**: one place may serve it and another not. Declare it where it is used.

An action's authority is never the resource's: each needs scopes and abilities of its own. The resource need not be served for its actions to be, but one that is excluded serves none. Under [`expose = all`](/sources/filament-panels#serve-the-whole-panel) the actions are found for you, and an entry only changes or excludes one.

### The key names where a person clicks

| Key | Is | The tool takes |
| --- | --- | --- |
| `index:<action>` | A header action of the list page | The form |
| `edit:<action>`, `view:<action>` | A header action of the edit or view page | The record's key and the form |
| `table:<action>` | A record action of the list page's table | The record's key, [`tab` and `filter`](#the-row-a-table-action-acts-on), and the form |
| `create:create` | The create page, submitted with its Create button | The page's form |
| `edit:save` | The edit page, submitted with its Save button | The record's key, and the fields to change: the record fills the rest |
| `edit:<relationship>:<action>`, `view:<relationship>:<action>` | A header or record action of a relation manager | The owner's key and the form. For a record action also the related record's key, such as `note_id`, and `tab` and `filter` |
| `<page>:<action>` | A header action of a page that manages related records | The owner's key and the form |
| `<page>:table:<action>` | A header or record action of that page's table | As for a relation manager |

Filament makes a relation manager read-only on a view page unless its `isReadOnly()` or the panel says otherwise, so name what changes something under `edit`.

### What the tool is called

`filament_<action>_<model>`: `filament_refund_order`, `filament_create_order`, `filament_save_order`. An action on related records adds the relationship: `filament_create_order_notes`. The action's own name is kept as it is; [`naming.verbs`](/concepts/naming) maps route names only.

`edit:archive` and `table:archive` want the same name. One is served and the other refused as `MCP_BRIDGE_NAME_TAKEN`, so declare the one you mean, or give one a name of its own:

```php
#[McpAction('edit:archive', scopes: ['orders:write'], abilities: ['archive-orders'])]
#[McpAction('table:archive', scopes: ['orders:write'], abilities: ['archive-orders'], name: 'archive_listed_order')]
```

- **The name is used as written**, without the `filament_` prefix. On a second panel that shows the same resource it starts with [that panel's word](/sources/filament-panels#settings-of-one-panel), or its id where it has none: `support_archive_listed_order`.
- **A name opens nothing.** Under `expose = all`, where one action is served for each name, renaming `edit:archive` does not bring in `table:archive`. Declare both to serve both.

### Settings of an action

| `#[McpAction]` | In its entry | Effect |
| --- | --- | --- |
| `scopes`, `abilities` | `scopes`, `abilities` | Who may call it. Required, unless `expose` is `all` |
| `confirm` | `confirm` | `true` asks for a confirmation, `false` never does, unset [infers it](#what-asks-for-a-confirmation) |
| `preview` | `preview` | Fields a confirmation shows, of the record or of the form: what the agent will write |
| `rateLimit` | `rate_limit` | A limit such as `10/minute` |
| `name` | `name` | [What the tool is called](#what-the-tool-is-called) |
| `withholdInput` | `withhold_input` | Form fields [an agent never fills](/sources/filament-forms#fields-an-agent-never-fills) |
| `readForm` | `read_form` | `true` also answers [what its form holds](/sources/filament-forms#read-a-form), `false` never does, unset follows `read_forms` |
| `exclude` | `exclude` | Never served |
| None | `accept_secrets` | Form fields taken [although they are secrets](/sources/filament-forms#secret-fields). In configuration only, since nothing lifts a refusal from the code it keeps out |

The first argument may be a list of keys that share the settings. Set in more than one place, the lists add up, any one excludes or asks for a confirmation, and one value, such as the rate limit or the name, comes from configuration, then the resource, then the class that has the button.

## The row a table action acts on

A person first has to see a row to click on it. So a record action of a table takes the `tab` and `filter` its [list](/sources/filament#filter-sort-and-choose-columns) takes, and looks for the row in the table as it opens when neither is sent.

```json
{"id": 7, "filter": {"trashed": true}}
```

That call finds a deleted record for a `RestoreAction`, which no page of the resource shows. An order a default filter hides is found the same way, with `{"filter": {"not_void": false}}`.

No filter reaches a record the table never shows this person: the table's own query and every `modifyQueryUsing()` scope apply to each call. A filter this person's table does not have is refused by name. A form field named `filter` or `tab` keeps that name, and the table's input is left out.

## What a call checks

A call runs as the token's owner on the panel's guard, like [a read](/sources/filament#what-a-call-checks). In order, it:

1. lets the person into the panel and asks `Resource::canAccess()`, and that of each [parent](/sources/filament-related-records#nested-resources) first;
2. finds the record through `Resource::resolveRecordRouteBinding()`, so one the resource hides is not found;
3. opens the page, which asks `canViewAny()`, `canCreate()`, `canEdit($record)` or `canView($record)`, or a related page's `canAccess()`. A table action finds its record again, through the table's own query;
4. for a relation manager, asks that the page shows it and that `canViewForRecord()` lets the person in, and finds the related record through its table, so one of another owner is not found;
5. refuses an action that is hidden, disabled or not authorised for this person and record, with `MCP_BRIDGE_FORBIDDEN`;
6. fills the form as the action fills it, then gives it [the answers](/sources/filament-forms#what-an-answer-changes) one field at a time, running each `afterStateUpdated()`;
7. runs the action or submits the page, Filament's validation first.

A record action with no `authorize()` is still bounded by the resource's query, the page's own check and, on a table, the table's query.

**Whose a new record is.** A field in `security.fill_from_auth` (`user_id` and `created_by` by default) is filled with the caller's id when a call makes a record, inside a group, a `KeyValue` or a list's items too: `meta.owner_id`, `lines.*.owner_id`. On a record that exists it is left as it is, because the policy was asked "may update", never "may reassign". A list with such a field in its items is then no input at all, since the items sent would replace whose each one is.

::: warning What a call does not do
The panel's middleware does not run: multi-factor authentication and `authMiddleware()` are not asked. An action that reads its `$arguments`, which only a browser passes, gets none. The page is never rendered, and a redirect is reported but not followed.
:::

## What it answers

| Outcome | Answer |
| --- | --- |
| The action ran | `action`, `status: success`, the `record` it made, the `notifications` it sent, the `redirect` a person would have followed, and the `time_zones` its time fields were read in. What the action's closure returns is not sent |
| The page was submitted | The same, with `action` `create` or `save` and the record's key |
| Either sent a danger notification | The same, with `status: uncertain` and the code `MCP_BRIDGE_UNCERTAIN` |
| The form did not validate | `MCP_BRIDGE_VALIDATION`, under the names the tool takes. Nothing ran |
| `halt()` or `cancel()` was called | `MCP_BRIDGE_FILAMENT_STOPPED`. What was written before it stays, unless the action runs in a database transaction |
| `failure()` was called | `MCP_BRIDGE_FILAMENT_FAILED`, with the failure notification |
| The action threw | `MCP_BRIDGE_SERVER_ERROR` |

**An uncertain answer** is an action that caught its own exception, sent a danger notification and returned. Part of its work may be saved, so it is no error, which a client would retry, and no success. Its `message` tells the agent to read the notifications and check the record first. The audit trail records the call as `failed`, and a retry with the same [idempotency key](/concepts/output-and-errors#retries-and-idempotency-keys) gets this answer again. For a problem the agent may retry safely, call `$action->failure()` or `$action->halt()` instead.

## Confirmations

`requiresConfirmation()` is a modal in the browser, and a tool call never sees it. The package asks with its own [confirmation](/guide/security#destructive-calls-and-confirmation) instead: the first call answers what it will do and a single-use handle, and the action runs when it is called again with that handle.

### What asks for a confirmation

With `security.destructive` at its default, `confirm`, an action asks when it:

- calls `requiresConfirmation()` or is coloured `danger`;
- decides either with a closure, since the manifest compiles with no record to ask it about;
- is a `DeleteAction`, `ForceDeleteAction`, `DetachAction` or `DissociateAction`.

`confirm: true` or `confirm: false` on the action beats this.

### Every change asks first

Set `confirm_changes` and every tool that changes something asks: each create, save and action. Reads never do.

::: code-group

```php [One action that does not]
#[McpAction('table:flag', scopes: ['orders:write'], abilities: ['flag-orders'], confirm: false)]
class OrderResource extends Resource
```

```php [In configuration]
'filament' => [
    'enabled' => true,
    'confirm_changes' => true,
    'actions' => [
        OrderResource::class => ['table:flag' => ['confirm' => false]],
    ],
],
```

:::

A panel's [own entry](/sources/filament-panels#settings-of-one-panel) may set it for that panel alone. These tools ask whatever `security.destructive` says, and are not marked destructive for it. A confirmation holds an agent back only as far as its client shows the preview to a person.

### What the confirmation shows

The record's title, and the fields `preview` names, as they are stored: an amount kept in minor units reads `50000` where the panel says "500.00 EGP". The title is left out where `withhold` names it, or where the resource hides it from this person or shows something else under that name.

To carry the modal's own words as well, set `sources.filament.modal_in_confirmation` to `true`. The confirmation then has a custom `modalHeading()` and the `modalDescription()` as `heading` and `description`, worked out for the record as the caller. Filament's default sentences are left out. It is off by default because these are the application's own sentences: `withhold` and `redact` work on fields, so a heading that names a withheld field would carry it to the agent.

| Refused at the first call | Refused only once the person has agreed |
| --- | --- |
| A secret, a withheld field, or a file where none is taken, in a group or an item too | What a rule of the form refuses |
| A record this person's panel does not show | What a hook of the form closes or works out: no `afterStateUpdated()` runs before anyone agreed, since it can write |
| With `modal_in_confirmation`, an action this person may not run for this record | Without it, an action this person may not run for this record |
| | A list the form does not take as a whole: too many items, or one that [cannot be told apart](/sources/filament-forms#what-no-agent-fills-in-an-item) |

An action with a time field names the zone each time is read in, as `time_zones`. For that, and for the modal's words or a group or list among the answers, the form is opened for the confirmation: the action's `mountUsing()` and form-filling hooks run, as when its modal opens.

## What is refused, and why

`mcp-bridge:lint` reports each of these as an error when you declared the action, and `mcp-bridge:tools --refused` lists them:

| Refused | Because |
| --- | --- |
| A bulk action | It runs on a selection of records, which an agent cannot make. |
| A wizard, in a modal or on a page | Its steps validate one at a time in the browser. |
| A button that is a link: one with a `url()`; a create, edit or view button where the resource has that page; the same button of a relation manager whose related resource has it | Filament never runs a link on the server. Declare `create:create` or `edit:save` for the page's form. A button that is a `modal()`, or has `livewireClickHandlerEnabled()`, is no link. |
| A button that only shows something, such as a `ViewAction` | It changes nothing. `get` reads the record. |
| An action inside another action's modal, a form field or a section's header | There is no page a person starts it from. A "Create and create another" in a modal's footer is left out, and its action served. |
| A form with a [file field](/sources/filament-forms#files) that takes no file here | No agent sends one. Name the field in `withhold_input` to serve the form without it. |
| A form with a [secret](/sources/filament-forms#secret-fields) that `accept_secrets` does not name | An agent's answers pass through the company that runs it. |
| A form with no record that requires a field [`withhold_input`](/sources/filament-forms#fields-an-agent-never-fills) names | Nothing would ever fill it. |
| A form field named like an input the tool has already: the record's, related record's or parent's key, `confirm`, `idempotency_key`, `options_for`, or `search` where the tool offers it | One name, two meanings. A disabled field of that name asks for nothing and is left out. |
| A key that is not one of [the forms above](#the-key-names-where-a-person-clicks), or that names a page, relationship or action the resource does not have | There is no telling which action is meant. |
| An action whose words need a record on a page that has none | Its modal fails in a browser too. |
| Any action, where Filament or Livewire lacks a member a run relies on | Running it half way is worse. See [Filament versions](/sources/filament#filament-versions). |
| Any action of a [panel with tenancy](/sources/filament-panels#a-panel-with-tenancy) whose entry does not switch it on | Nothing would name the tenant. |
