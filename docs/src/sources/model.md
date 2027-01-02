# Models

An Eloquent model becomes up to five tools, one per operation: `model_list_courses`, `model_get_course`, `model_create_course`, `model_update_course` and `model_delete_course`.

A model has the least to inherit and the most reach. So its tools exist only where the model opts in, names a scope and an ability, **and** has a policy method for the operation.

## Declare a model

Put three attributes on the class:

```php
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool(operations: ['list', 'get', 'create'])]
#[McpScope('courses:write')]
#[McpAbility('manage-catalogue')]
class Course extends Model
{
    protected $fillable = ['title', 'status', 'price'];

    protected function casts(): array
    {
        return ['status' => CourseStatus::class, 'price' => 'decimal:2'];
    }
}
```

Then switch the source on, with the operations any model may offer:

```php
// config/mcp-bridge.php
'sources' => [
    'model' => [
        'enabled' => true,
        'operations' => ['list', 'get', 'create', 'update'],
    ],
],
```

With a `CoursePolicy` that has `viewAny`, `view` and `create`, the agent now has `model_list_courses`, `model_get_course` and `model_create_course` on the `ops` server. There is no `model_update_course`: the attribute narrows the configuration's list for this model, and never widens it.

The attributes are the only way to opt a model in. A package's model cannot carry them: extend it in a class of your own under `paths`.

### What it needs to be opted in

`#[McpTool]`, `#[McpScope]`, `#[McpAbility]` and a registered policy with a method for each operation:

| Operation | Policy method |
| --- | --- |
| `list` | `viewAny` |
| `get` | `view` |
| `create` | `create` |
| `update` | `update` |
| `delete` | `delete` |

A model with no policy has no tools. A policy without the method for an operation has no tool for it, and `mcp-bridge:tools --refused` names the method.

### One scope for every operation

The scope and the ability cover every operation of the model: there are no per-operation ones. In the example, a token with only `courses:read` cannot even list courses.

- **To tell reading and writing apart by person**, put the read scope on the model and let the policy decide the writes. It is asked on every call.
- **To give out tokens that only read**, enable `list` and `get` alone, and expose the writes as routes or actions with a scope of their own.

### Settings, on the class or in configuration

| Setting | On the model | In `sources.model` |
| --- | --- | --- |
| Operations | `#[McpTool(operations: ['list', 'get'])]`, which only narrows | `operations` |
| Name | None: names are generated | None: the prefix is [`naming.source_prefixes`](/concepts/naming#source-prefixes) |
| Title | `#[McpTool(title:)]` | None |
| Who may call it | `#[McpScope]`, `#[McpAbility]`, and the policy | `require_policy` |
| The rules of a write | `#[McpInput(CourseStoreRequest::class)]` | None |
| Filters, sorts, page size | `#[AllowFilter]`, `#[AllowSort]`, `#[Paginate]` | None: `output.max_items` caps every list |
| Relations | `#[AllowInclude]` | None |
| Confirmation | `#[McpConfirm]`, for every operation of the model | `confirm` in [its entry](/reference/configuration#classes). `security.destructive` is for every tool |
| Rate limit | `#[McpRateLimit(10)]` | `rate_limit`, one limit or `['read' => ..., 'write' => ...]`, or one limit in [its entry](/reference/configuration#classes) |
| An input's description, or hiding one | `#[McpParam]` | None |
| Server | `#[McpGroup('catalogue')]`, for a server whose `groups` claims it | `server` |
| Keys left out of the answer | `$hidden`, `#[McpOutput(withhold:)]` | None: `security.withhold` is for every tool |
| Never served | `#[McpIgnore]` | `exclude` in [its entry](/reference/configuration#classes) |

A `description` on `#[McpTool]` is not read, since each operation describes itself, and the lint says so.

An attribute beats the source's setting. An entry under [`classes`](/reference/configuration#classes) holds one class back without touching its code, and never serves one:

```php
// config/mcp-bridge.php
'classes' => [
    App\Models\Course::class => ['confirm' => true, 'rate_limit' => '30/minute'],
],
```

What it says holds for every operation of the model.

## The schema comes from the model

| Operation | Input |
| --- | --- |
| `list` | Filters, sorts, includes and paging, as a [route list](/guide/list-endpoints) takes them. Every exposed column is a filter, and a sort together with the key and the timestamps. A typed or enum column is matched exactly, an untyped one by part of its text. |
| `get` | The model's key, and `include` when the model declares relations. |
| `create` | The exposed columns, typed from their casts. A backed enum cast lists its values. |
| `update` | The key, and the exposed columns. |
| `delete` | The model's key. |

**The exposed columns** are the `$fillable` ones, less those in `$hidden` and those `security.redact` matches: a name that contains a listed entry, ignoring case, so `api_token` goes with `token`. A column `security.withhold` names, or that `$visible` leaves out, is no filter and no sort, and stays writable. A column that is not offered is never written.

::: warning Hidden and secret columns are left out of filters, sorts and writes
A filter or a sort on a hidden column would give its value away a row at a time. Laravel's default `User` has `password` both fillable and hidden, so a `User` opted in offers no filter on it, no sort by it and no write to it. To let an agent write such a column, name it in the rules of an `#[McpInput]`, which are taken as written.
:::

**With `#[McpInput]`**, the request's rules replace the columns for `create` and `update`, and say what is required:

```php
#[McpTool]
#[McpScope('courses:write')]
#[McpAbility('manage-catalogue')]
#[McpInput(CourseStoreRequest::class)]
class Course extends Model { /* ... */ }
```

**A column of the actor's**, one named in `security.fill_from_auth` (`user_id` and `created_by` by default), is no input. `create` writes the actor's id into it, and `update` leaves it alone.

### Relations are opt-in

A model tool loads no relation until the model names it with `#[AllowInclude]`:

```php
#[McpTool]
#[McpScope('courses:write')]
#[McpAbility('manage-catalogue')]
#[AllowInclude(['courses', 'courses.lessons'])]
#[AllowInclude('coursesCount', type: 'count')]
#[AllowInclude('notes', ability: 'see-notes')]
class Programme extends Model { /* ... */ }
```

- `list` and `get` both gain an `include` input. `get` loads the relation after the policy has answered about the record.
- A relation with an `ability` exists only for the actors the Gate allows. Anyone else is told which includes they may have.
- A relation in the model's `$hidden` is never offered, whatever the attribute says.
- `query.max_include_depth` and `query.max_includes` cap them, as on a route.

`#[AllowFilter]`, `#[AllowSort]` and `#[Paginate]` add to what the columns gave, so one filter can get a type or a description without restating the rest.

## What a call does

`ModelExecutor` asks the policy as the actor on every call, about the record wherever there is one, then runs the operation:

| Operation | Answer |
| --- | --- |
| `list` | A page of records, with the includes asked for. |
| `get` | The record, with the includes asked for. A missing key is a not-found error. |
| `create`, `update` | The record. |
| `delete` | `{ "deleted": true, "id": ... }`. |

- **No API Resource runs.** The answer is the record's `toArray()`, so `$hidden`, `$visible`, `$appends` and the casts apply to it and to every relation loaded. It can therefore differ from what your REST route returns: hide a column on the model, or expose the route instead.
- **A write your application stops**, with an observer or a listener that returns `false` from an event such as `deleting`, answers `MCP_BRIDGE_CANCELLED`, and the record is unchanged.

## Safety

`list` and `get` only read, `update` is idempotent, `create` is a plain write, and `delete` is destructive, so it asks for [confirmation](/guide/security#destructive-calls-and-confirmation) by default.

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.model.enabled` | `false` | Switch the source on. |
| `sources.model.operations` | `['list', 'get']` | Which operations become tools. An empty list is none. |
| `sources.model.require_policy` | `true` | Require a policy method per operation, and ask it per record. |
| `sources.model.paths` | `['app/Models']` | Where classes are scanned. |
| `sources.model.server` | none | The server these tools are served from. Unset, it is `ops`, which [lists the source](/guide/servers-and-modules#where-a-tool-lands). |
| `sources.model.rate_limit` | none | The limit of a model without `#[McpRateLimit]`, such as `30/minute`. Compile time. |

::: danger Leave `require_policy` on
With it off, no policy is required or asked, and the scope and the ability are all that stands between an agent and the table.
:::
