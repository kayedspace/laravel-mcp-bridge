# Schema inference

The package's central bet is that you have already written the schema. A FormRequest says what a valid write looks like, a route says which parameters it takes, a command signature names its arguments and options, a constructor types its parameters. The work is deciding **what to expose**, not describing it again.

## The layers

For a route, the layers merge in this order, and a later layer wins per field:

| # | Layer | Reads |
| --- | --- | --- |
| 1 | Route parameters | `{course}` placeholders, route model binding, the values of a string-backed enum the action takes, and `where*` constraints. |
| 2 | Validation rules | The FormRequest type-hinted by the action, or the one named by [`#[McpInput]`](/reference/attributes#mcpinput). When there are none, or they could not be read, the route's operation in the document `schema.openapi` names. See [the OpenAPI fallback](#the-openapi-fallback). |
| 3 | API documentation | Scramble attributes and Scribe docblock annotations. See [documentation packages](/guide/documentation-packages). |
| 4 | The allowed query | Spatie chains, query attributes or a shared definition. See [list endpoints](/guide/list-endpoints). |
| 5 | This package's attributes | [`#[McpParam]`](/reference/attributes#mcpparam), the most specific layer. |
| 6 | Application-filled fields | `security.fill_from_auth` hides them, for every source. |

```mermaid
flowchart LR
  L1["Route<br/>parameters"] --> L2["Validation<br/>rules"] --> L3["API<br/>documentation"] --> L4["Allowed<br/>query"] --> L5["#[McpParam]"] --> L6["fill_from_auth<br/>hides"] --> IS[("InputSchema")]
  IS --> JC["JsonSchemaCompiler"] --> OUT(["What the agent reads"])
```

Later layers win per field, not per schema: a rule that types `status` as a string and an `#[McpParam]` that gives it an enum produce one field with both, and the field remembers every layer that touched it. `JsonSchemaCompiler` turns the merged `InputSchema` into `Illuminate\JsonSchema` types for `laravel/mcp` and adds keywords for keyed inputs when the tool is serialized.

Other sources start from a different first layer:

| Source | Schema comes from |
| --- | --- |
| Command | The signature: arguments, options, flags and `*` lists, with their descriptions and defaults. Global console options are left out. |
| Job | The constructor's typed parameters. A user parameter is the caller or an agent's choice, as the code declares. |
| Action | The request named by `#[McpInput]`, or `rules()` when the action has them, plus the records and users of its signature; otherwise `handle()` or `__invoke()` parameters. |
| Model | `$fillable` and casts for writes, the key for `get` and `delete`, and the query layer for `list`. |
| Filament | What the table searches, sorts and filters by for a list, the record's key for a `get`, and the [fields of the form](/sources/filament-forms#what-each-field-takes) for an action. |
| Remote | The remote tool's own `inputSchema`, as it stands. |
| OpenAPI | The operation's `path` and `query` parameters and its `application/json` request body, with references resolved. See [OpenAPI documents](/sources/openapi#the-schema-comes-from-the-document). |

## From validation rules

The rule reader understands the common rules and records what it cannot express, rather than dropping it.

| Rule | Becomes |
| --- | --- |
| `required`, `present`, `nullable`, `sometimes` | `required` and `present` mark the key as required. `present` alone also allows an empty value. `nullable` allows `null`, and `sometimes` makes the key optional. |
| `string`, `integer`/`int`, `numeric`/`decimal`, `boolean`/`bool`/`accepted`/`declined` | A typed field. |
| `array`, `list` | `array` maps to a JSON object. `list` maps to a JSON array. |
| `email`, `url`, `uuid`, `ulid`, `ip`, `date` | A string with the matching `format`. |
| `in:a,b,c` | An `enum`. |
| `min`, `max`, `size`, `between` | Bounds, interpreted by the field's type. A value outside them is sent as the agent wrote it, and your rule refuses it; only a `per_page` over its maximum is lowered. |
| `regex` | A `pattern`. |
| `exists:table,column` | A description: "The id of an existing ...". |
| `file`, `image`, `mimes`, `mimetypes`, `extensions`, `dimensions`, `File` rules | A staged-upload id, with `min`, `max`, `size` and `between` said in KB. See [file uploads](/guide/uploads). |
| `date_format`, and the rules that compare the field with another field or a value: `after`, `after_or_equal`, `before`, `before_or_equal`, `date_equals`, `same`, `different`, `gt`, `gte`, `lt`, `lte`, `in_array`, `required_if`, `required_unless`, `required_with`, `required_with_all`, `required_without`, `required_without_all`, `required_if_accepted`, `required_if_declined`, `accepted_if`, `declined_if`, `prohibited_if`, `prohibited_unless`, `prohibits` and the `missing_*` rules | Said in words in the description, because the schema subset cannot express them: `after_or_equal:starts_on` reads "Also validated: it must be on or after starts_on." The other field is named as the agent sends it, or on a Filament form by its label. A rule whose other field cannot be read says "further checks run when it is sent". |
| `confirmed` | On a route, a hidden `<field>_confirmation` filled from the field, so the agent sends the value once. Elsewhere, "it must match `<field>_confirmation`" in the description. |

A custom rule object becomes a note on the field saying no schema can express it, unless a class in `schema.rule_mappers` says what it means. See [`MapsRules`](/reference/php-api#mapping-your-own-validation-rules).

Dotted rules such as `address.city` become nested paths. A wildcard such as `labels.*` describes each value of its parent field. An object parent uses `additionalProperties` for the value schema, and `min` and `max` count keys through `minProperties` and `maxProperties`. An array parent uses `items` for the value schema and counts items through `minItems` and `maxItems`. A lone rule such as `tags.*` also produces an array when the parent is undeclared.

Inputs travel to the route the way the verb implies: `GET` and `DELETE` inputs go in the query string, everything else in a JSON body, and path parameters are substituted into the URI.

### Rules that need request state

The manifest is compiled once for every user and every tenant, with no live request, so a FormRequest is read the way the framework builds one, minus the validation: from a blank request, on its route bound to blank instances of the models the action type-hints, with a blank instance of the guard provider's user model, and `rules()` called through the container. A rule that reads `$this->route('course')->id` or `$this->user()->getKey()` therefore reads, with a null where the value would be.

What the application itself starts, such as a tenant, it starts in `schema.context`: a class implementing `KayedSpace\McpBridge\Contracts\ProvidesSchemaContext`, resolved from the container and run around every reading. The [Filament source](/sources/filament-panels#compiling-with-nobody-signed-in) reads its resources' tables, infolists, tabs and forms inside the same context.

```php
use Closure;
use KayedSpace\McpBridge\Contracts\ProvidesSchemaContext;

class StandInTenant implements ProvidesSchemaContext
{
    public function __invoke(Closure $read): mixed
    {
        tenancy()->initialize(Tenant::query()->firstOrFail());

        try {
            return $read();
        } finally {
            tenancy()->end();
        }
    }
}
```

```php
// config/mcp-bridge.php
'schema' => [
    'context' => App\Mcp\StandInTenant::class,
],
```

End what you start, also when the reading throws: the manifest may be compiled inside a live request. The values these readings bake into a rule (an ignored id, a tenant key) describe the input and are never used to validate a call; a route tool's own FormRequest validates its call inside the real request.

A `rules()` that still throws gives that tool none of the fields its rules describe, so an agent sending them is refused as sending unknown arguments, unless [the OpenAPI fallback](#the-openapi-fallback) describes them. The build goes on, and `mcp-bridge:lint` reports it as `MCP_BRIDGE_LINT_RULES_UNREADABLE`, naming the exception and its message.

### The OpenAPI fallback

An action that validates inline with `$request->validate()`, or whose FormRequest cannot be read ahead of a request, leaves the rules layer empty. When the application publishes an OpenAPI document, `schema.openapi` names it, and such a route takes its inputs from its operation there:

```php
// config/mcp-bridge.php
'schema' => [
    'openapi' => 'scramble',                        // the document dedoc/scramble generates
    // 'openapi' => base_path('docs/openapi.yaml'), // or a file path or URL, JSON or YAML
],
```

- **When it applies.** Only to a route tool whose rules came back empty, whether the route has none or they threw. A route whose rules were read gains nothing from the document, because those rules are what validate the call.
- **Where it sits.** In place of the rules layer, after route parameters and before API documentation attributes, the allowed query and `#[McpParam]`, which still win per field as they do over rules.
- **What it adds.** The operation's `query` parameters and its `application/json` request body, read as an [OpenAPI source](/sources/openapi#the-schema-comes-from-the-document) reads them, with references resolved. Path parameters are left to the route, so a route parameter keeps the type and constraint the route gives it.
- **Matching.** By HTTP method and path. Placeholders match by position, not by name, so the route `courses/{course}/lessons/{lesson?}` matches the document's `/courses/{id}/lessons/{lessonId}`. A document's paths sit below its first server, so `/lessons` under `https://example.test/api/v1` is the route `api/v1/lessons`; a path that already carries the prefix matches too. For `scramble`, paths are read relative to `scramble.api_path`, as Scramble writes them.
- **Where a field came from.** Each field it adds carries the origin `openapi:scramble`, or `openapi:` and the file's name, so `mcp-bridge:tools <tool> --explain` shows which fields the document supplied.

The document is loaded once per process, and only when a route needs it. With `scramble` and Scramble not installed, the setting is ignored. `mcp-bridge:doctor` reports a document it cannot read, or a Scramble that is missing or cannot generate one, under "OpenAPI schema fallback". The default, `null`, reads no document.

## Refining a field

Use [`#[McpParam]`](/reference/attributes#mcpparam) to describe, retype, constrain, give an example to, or hide one field by its dot path. It is the most specific layer, so it beats rules, route parameters and documentation attributes.

```php
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool(description: 'Revenue by course.')]
#[McpParam('from', description: 'Start date, inclusive.', example: '2026-01-01')]
#[McpParam('currency', enum: ['usd', 'eur'], type: 'string')]
#[McpParam('internal_flag', hidden: true)]
public function index(): JsonResponse { /* ... */ }
```

Refine; do not duplicate. A second schema beside the FormRequest is the duplication this package exists to remove.

When an action validates inline or type-hints a plain `Request`, name the rules source with [`#[McpInput]`](/reference/attributes#mcpinput):

```php
#[McpTool(description: 'Create a course from an inline validated request.')]
#[McpInput(CourseStoreRequest::class)]
public function storeInline(Request $request): JsonResponse { /* ... */ }
```

A [`spatie/laravel-data`](https://github.com/spatie/laravel-data) class is a rules source wherever a FormRequest is: name one with `#[McpInput]`, or type-hint one on an action's `handle()` or a job's constructor. Its property types and validation attributes are read through the object's own `getValidationRules()`, and a parameter typed as one is built with `validateAndCreate()` from the flat arguments, so the agent sees the object's fields rather than a nested object to guess the shape of.

## What the schema cannot express

The compiler supports a subset of JSON Schema. Constraints such as `oneOf`, `const` and `exclusiveMinimum` are outside that subset. Validation rules the compiler cannot express stay in the field description so the agent still reads the constraint.

A job or action parameter with no type, a closure, or an interface that is not a model cannot be built from JSON. Rather than expose a tool that fails on its first call, the candidate is refused at compile time with the parameter and the reason named. Fix it by typing the parameter, or keep the class out with `#[McpIgnore]`.

## Seeing the result

```bash
php artisan mcp-bridge:export --format=markdown
php artisan mcp-bridge:export --format=json --path=storage/tools.json
```

`export` compiles fresh and writes every tool with its description, target, safety, scopes and visible inputs. Read it the way an agent would. The `schema` resource lists the same thing over the protocol for connected clients; hidden fields are left out of both.
