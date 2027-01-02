# Related records

Serve the table of a relation manager, or of a page that extends `ManageRelatedRecords`, as a read tool of its own: `filament_list_order_related_notes` lists one order's notes. It searches, sorts, filters and narrows as [any other list](/sources/filament#filter-sort-and-choose-columns).

## Declare a list

On the class that shows the table, or in configuration by page and relationship:

::: code-group

```php [On the relation manager]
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

```php [In configuration]
// config/mcp-bridge.php
'filament' => [
    'enabled' => true,
    'panel' => 'admin',
    'relations' => [
        App\Filament\Resources\OrderResource::class => [
            'view:notes' => ['scopes' => ['orders:read'], 'abilities' => ['view-orders'], 'withhold' => ['internal']],
            'payments:table' => ['scopes' => ['payments:read'], 'abilities' => ['view-payments']],
        ],
    ],
],
```

:::

| Entry | Names |
| --- | --- |
| `view:<relationship>`, `edit:<relationship>` | The relation manager for that relationship on the view or edit page |
| `<page>:table` | The table of a page that manages related records, by the page's name in `getPages()` |

Each list needs a scope and an ability of its own. The resource's are never borrowed: who may read orders has not been given leave to read what is written about them. Under [`expose = all`](/sources/filament-panels#serve-the-whole-panel) every such table is found and served without an entry.

| To | On the class | In the entry |
| --- | --- | --- |
| Serve the list | `#[McpTool]` | The entry itself |
| Say who may call it | `#[McpScope]`, `#[McpAbility]` | `scopes`, `abilities` |
| Keep fields back | `#[McpOutput(withhold: [...])]` | `withhold` |
| Ask for a confirmation, or limit calls | `#[McpConfirm]`, `#[McpRateLimit]` | `confirm`, `rate_limit` |
| Put it in a group | `#[McpGroup]` | None |
| Never serve it | `#[McpIgnore]` | `exclude` |

- **The attributes serve the list for every resource that shows the class**, on a panel `sources.filament.panel` names. An entry adds to them for one resource, as it does for [a resource](/sources/filament#when-both-are-there).
- **They are about the list alone.** Each button is declared beside them, with an [`#[McpAction]`](/sources/filament-actions#declare-an-action) that has its own scopes and abilities.
- **A relation manager on both pages** is served from the view page, unless an entry names the edit page. Two entries for one relationship want one name: one is served, the other refused as `MCP_BRIDGE_NAME_TAKEN`.
- **An entry is refused** when it has neither of the two forms, when its page or relationship does not exist, or when no column can be read without a request.

The word `related` in the name keeps the tool apart from `filament_list_order_notes`, which lists an `OrderNote` resource and reads the notes of every order.

## What a call answers

```json
{"id": 7, "search": "late", "sort": "-created_at"}
```

1. The owner is found through its resource's own query. One the resource hides is not found, and neither is anything related to it.
2. The page is opened, which asks whether this person may. A relation manager the page leaves out, or whose `canViewForRecord()` says no, answers `MCP_BRIDGE_FORBIDDEN`, and so does a page whose `canAccess()` says no.
3. The rows come from the table's own query, with its tabs, filters and default sort and the properties `NotesRelationManager::make([...])` sets. They are never another owner's.
4. Each column's visibility is asked, as [for any list](/sources/filament#who-sees-a-field).

Every row carries the related record's key. An action on one, such as `edit:notes:delete`, takes it as `note_id`: the relationship's name in the singular and snake case, then the key's, so `order_item_id` for `orderItems`. Where `allowDuplicates()` lets a record be attached twice, `note_id` is the key of the link instead, since the record's own would not say which of the two is meant.

A column of the link, `TextColumn::make('pivot.role')`, is a field like another. Filament puts it on the related record too, so a table may call it `role` and a filter `memberships.role`: a name withheld, or in the pivot model's `$hidden`, is held back under all three.

## What is kept back

A field of the related records is never sent, and no search, sort or filter on it is offered, when any of these name it:

| Named in | Written as |
| --- | --- |
| The `withhold` of an entry for that relationship, or the `#[McpOutput(withhold:)]` of the class that shows it. It counts on every page, and for the search of its [attach and associate actions](/sources/filament-forms#find-a-record-to-attach) | `body` |
| The `withhold` of the related resource: the one the class names in `$relatedResource`, or else the panel's resource for the related model | `body` |
| The `withhold` of the owner's resource | `notes.body`. Its `notes` alone refuses the whole list |

## Nested resources

A resource [nested](https://filamentphp.com/docs/5.x/resources/nesting) under another has its parent's key in every URL. Its tools take that key as a required input, before their own. With a `TaskResource` whose `$parentResource` is `ProjectResource`:

| Tool | Takes |
| --- | --- |
| `filament_list_tasks` | `project_id`, and what any list takes |
| `filament_get_task` | `project_id` and `id` |
| Its creates, edits, other actions and lists of related records | `project_id`, and what each takes otherwise |

The input is the parent's name in the URL and the key its resource finds a record by: `project_id`, or `project_slug` when `ProjectResource` finds a project by its slug. A resource nested twice takes both keys, the outermost first.

On every call:

1. Each parent resource's `canAccess()` is asked before any record is looked for, and then the resource's own.
2. Each parent is found through its own resource, and under its own parent. One the panel would not show this person, or a key left out, is `MCP_BRIDGE_NOT_FOUND`. A call never answers with the records of every parent.
3. The page opens under that parent: a list holds its records alone, a record of another parent is not found, and a create makes the record under it.

Under `expose = all` each parent has to answer for the person as well, with its policy's `viewAny` or, under [`authority = resource`](/sources/filament-panels#authority-from-the-resource), its own check. A tool whose parent has no such answer is refused, and the refusal names the parent. Excluding the parent switches off the parent's own tools, not those nested under it.
