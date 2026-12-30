# Routes

HTTP routes are the primary source, and the only one that follows the configured [`mode`](/reference/configuration#top-level). A route arrives already wrapped in middleware, a guard, a FormRequest and usually a policy, and a tool call inherits all of it.

## What it exposes

Any route bound to a controller action: `[CourseController::class, 'index']`, or an invokable controller. Closure routes are never tools, because they carry no attributes and no FormRequest to infer a schema or an opt-in from.

A route must also pass the structural filter in `discovery`:

| Key | Effect |
| --- | --- |
| `prefixes` | The URI must equal a prefix or start with `prefix/`. Default `['api']`; `*` is any. |
| `include` | The route's URI, name or controller must match one of these `Str::is` patterns. Default `['*']`. |
| `exclude` | A match on URI, name or controller removes the route. Default `['api/*/webhooks/*', 'api/internal/*']`. |
| `methods` | HTTP methods considered; `*` is any. `HEAD` and `OPTIONS` are never tools. |
| `domains` | Hosts to discover from. Default `['*']`. |
| `middleware` | Patterns a route's middleware must all match. A requirement list, so empty requires nothing. |

Every allowlist reads the same way: `*` is everything and an empty list is nothing. `exclude` is the other kind and takes away from what the allowlists granted. A wildcard in `prefixes` also declares no prefix to strip from derived names, so `api/v1/courses` becomes `list_api_courses` rather than `list_courses`; name the real prefix, or name the tools with `#[McpTool(name: ...)]`.

When one route answers both `PUT` and `PATCH`, they collapse into a single update tool.

## What it needs to be opted in

In the default `opt-in` mode, `#[McpTool]` on the controller action, or on the controller class to cover every action in it (a method-level attribute overrides the class). `#[McpIgnore]` excludes a route in any mode and wins over every opt-in. What `read-only` and `opt-out` expose is on the [security page](/guide/security#routes-follow-the-mode).

Scopes and abilities are optional here. Declare `#[McpScope]` and `#[McpAbility]` when you want the tool to demand more than the route does, for example a narrow token scope for an agent.

### Three places to declare a route

A named route can be opted in, asked to confirm and given abilities in any of three places. Use whichever keeps your allow-list where your team looks for it.

::: code-group

```php [Attribute]
#[McpTool]
#[McpConfirm('Publish this course to every subscriber?')]
#[McpAbility('manage-courses')]
public function publish(Course $course) { /* ... */ }
```

```php [config/mcp-bridge.php]
'routes' => [
    'api.v1.courses.publish' => [
        'tool' => true,
        'confirm' => 'Publish this course to every subscriber?',
        'abilities' => ['manage-courses'],
    ],
],
```

```php [Service provider]
use KayedSpace\McpBridge\Facades\McpBridge;

public function boot(): void
{
    McpBridge::routes([
        'api.v1.courses.publish' => [
            'tool' => true,
            'confirm' => 'Publish this course to every subscriber?',
            'abilities' => ['manage-courses'],
        ],
    ]);
}
```

:::

An entry takes the same keys wherever it is written: `tool`, `confirm` (`true`, or the message to show), `abilities`, `name`, `title`, `description`, `rate_limit`, the [withholding](#withholding-fields) keys and [`audit_mask`](/guide/audit-and-events#masking-one-tool-s-arguments). `McpBridge::routes()` writes into the `routes` setting, so a module's provider can add its own routes to the application's file.

When a route is declared in more than one place:

- **One value** (`name`, `title`, `description`, `rate_limit`, the confirmation message) comes from the service provider, then the file, then the attribute.
- **Exposure guards add up.** The route is a tool if any place opts it in, and asks for confirmation if any place asks. Abilities, withheld fields and masked arguments are the union of all three. No place takes away what another asks for: `'confirm' => false` does not remove an `#[McpConfirm]`.
- **`#[McpIgnore]` wins** over every opt-in, as do exclusions in your API documentation.

An entry needs `'tool' => true` to opt a route in: one that only renames a route or sets its limit changes nothing about whether it is served. Only a named route can be declared outside its code; an unnamed one takes the attribute. Entries are read when the manifest compiles, so with `discovery.cache` on, run `mcp-bridge:cache` after changing them, as after changing an attribute. `mcp-bridge:lint` warns about an entry whose route discovery never finds (`MCP_BRIDGE_LINT_UNKNOWN_ROUTE`).

## Withholding fields

Some fields are not an agent's business even on a route it may call: a margin in a list's rows, the owner of a record an agent creates. Name them, for every route tool or for one route:

```php
// config/mcp-bridge.php
'sources' => [
    'route' => [
        'withhold' => ['internal_notes'],   // removed from every route tool's answer
        'withhold_input' => ['owner_id'],   // taken from no agent on any route tool
    ],
],

'routes' => [
    'api.v1.invoices.store' => [
        'withhold' => ['margin'],
        'withhold_input' => ['discount', 'lines.*.price'],
    ],
],
```

The attribute twins are `#[McpOutput(withhold: ['margin'])]` and `#[McpParam('discount', withhold: true)]`, and `McpBridge::routes()` takes the same keys. Every place adds to the others.

- **Output.** A withheld key is removed from the answer at any depth, from `included`, `meta` and `pagination` too, matched as [`security.withhold`](/guide/audit-and-events#withholding) matches: the exact name, or for a dotted one such as `customer.address` the `address` inside `customer`. Paging and related records are read from the answer once withheld, so withholding `meta` takes the `pagination` read from it along, and withholding `included` its records, inlined or not. Withholding a JSON:API relationship also drops the records it pointed at from `included`. The names are read when the tool is called, so one added to the configuration holds before the manifest is cached again. Output names do not touch the input: a list tool still takes `filter.margin` if the route allows it, as `security.withhold` does not either, so withhold the input too where a filter would give the value away a row at a time. The tool's advertised output schema still names a withheld key when `#[McpOutput(fields:)]` or API documentation lists it, as it does for `security.withhold`: leave the key out of `fields` too. Withholding shapes a successful answer only; an error answer's `message` and `errors` reach the agent as the route wrote them, so keep withheld values out of error messages.
- **Input.** A withheld field is left out of the tool's input and refused by name, with a `422`, when an agent sends it anyway, so the agent knows its value did not count. A field of a list's items is named with or without its `*`, `lines.*.price` or `lines.price`, as on every source: the whole `lines` list is then withheld, since its items carry no key and a list an agent sent could not keep the values it never saw. The configuration's names are read again on every call, so a name added there is refused before the manifest is cached again.

A required field the agent may not send makes every call fail the route's own validation; fill it in the controller, or with [`security.fill_from_auth`](/reference/configuration#security) when it is the acting user. A withheld field sent to a tool that asks for confirmation is refused when the confirmed call runs, after the confirmation step, so the agent is asked to confirm a call that will then be refused.

## Example

An ordinary controller. Nothing is written for agents except the attributes.

```php
use KayedSpace\McpBridge\Attributes\AllowFilter;
use KayedSpace\McpBridge\Attributes\AllowSort;
use KayedSpace\McpBridge\Attributes\McpConfirm;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Query\ApiQuery;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

class CourseController extends Controller
{
    #[McpTool(description: 'List courses. Filter by title or status, sort, and page through them.')]
    #[AllowFilter('title')]
    #[AllowFilter('status', type: 'exact')]
    #[AllowSort('title')]
    #[AllowSort('created_at', default: 'desc')]
    public function index(): JsonResponse
    {
        return new JsonResponse(['data' => ApiQuery::fromAttributes(Course::class)->paginate()->items()]);
    }

    #[McpTool(description: 'Read one course by its id.')]
    public function show(Course $course): JsonResponse
    {
        return new JsonResponse(['data' => $course]);
    }

    #[McpTool(description: 'Create a draft course.')]
    public function store(CourseStoreRequest $request): JsonResponse
    {
        return new JsonResponse(['data' => Course::query()->create($request->validated())], 201);
    }

    #[McpTool(description: 'Delete a course for good.')]
    #[IsDestructive]
    #[McpConfirm('Permanently delete this course?')]
    public function destroy(Course $course): JsonResponse
    {
        $course->delete();

        return new JsonResponse(null, 204);
    }
}
```

With routes named `api.courses.index`, `api.courses.store`, `api.courses.show` and `api.courses.destroy`, this compiles to `list_courses`, `create_course`, `get_course` and `delete_course`. `list_courses` offers the `title` and `status` filters and the two sorts, and `ApiQuery` applies the same declaration to the real query, so the two cannot drift. The `store` schema is the rules of `CourseStoreRequest`, `show` takes a typed `course` id, and `destroy` asks for confirmation before it runs.

A path parameter the action types as a string-backed enum, such as `CourseStatus $status` for `{status}`, lists the enum's values, so an agent sends `published` rather than guessing. A `where` constraint that lets fewer values through shortens the list, and so does `#[McpParam('status', enum: ['draft', 'published'])]`. That attribute changes what the agent is told, not what the route accepts. A parameter the application binds itself with `Route::bind()` has no list, since its binding decides which values it takes.

A FormRequest whose rules read the bound model or the user, such as an update request that ignores its own row in a `unique` rule, is read on its route with blank models and a blank user; see [rules that need request state](/concepts/schema#rules-that-need-request-state). A controller parameter typed as a user model is a route-bound record like any other, under the route's own authorisation, so the [user parameter](/sources/action#user-parameters) rule of jobs and actions does not apply.

Customising what the agent sees, with the attributes that apply to routes:

```php
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpExample;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpRateLimit;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool(name: 'publish_course', description: 'Publish a course.')]
#[McpScope('courses:write')]
#[McpAbility('manage-courses')]
#[McpRateLimit(10)]
#[McpParam('note', description: 'Shown to subscribers.', example: 'Now live')]
#[McpExample(input: ['course' => 12], description: 'publish course 12')]
public function publish(int $course): JsonResponse { /* ... */ }
```

## How a route tool runs

`RouteExecutor` builds a request for the route's URI and verb, substitutes path parameters, puts query inputs in the query string and write inputs in a JSON body, and hands it to the HTTP kernel. The route behaves exactly as for a REST client: the global middleware (trimmed input, maintenance mode, whatever your application adds, such as tenant or locale resolution), the route's own middleware, FormRequest validation and policies all run, and an exception the route throws reaches your exception handler, so it is reported and rendered as it would be for any request.

- The request is made on the outer request's scheme and host, with the caller's IP address, so a URL the route builds points at the application and an IP-keyed throttle sees the agent. From a console (`mcp-bridge:call`, a stdio server) the host is `app.url`.
- A path parameter agents never see, such as the `user_id` in `people/{user_id}/orders`, is the signed-in person's id on every method when [`security.fill_from_auth`](/reference/configuration#security) or `fromAuth: true` hides it. Declare `#[McpParam('user_id', fromAuth: false)]` on a tool that is about someone else, and let its policy decide. A tool whose path needs a parameter hidden any other way is refused when it compiles, since nothing would fill it.
- A path value that is missing or empty, or that holds a `.` or `..` segment, answers `MCP_BRIDGE_VALIDATION` and nothing is called.
- It reaches the tool's own route or none. A path value is part of the address, so `all` sent for `parcels/{parcel}` names `parcels/all`; when the router matches a route other than the tool's, by path or by domain, the call answers `MCP_BRIDGE_NOT_FOUND` and nothing is called.
- The outer `Authorization` header is forwarded, and the already-authenticated user is handed to each guard in `security.guards`, and with `security.route_guards` on to each guard the route's `auth:` middleware names whose provider model is the user's, so that middleware passes without authenticating twice.
- The headers in `execution.forward_headers` (`Accept-Language` and `User-Agent` by default) are copied from the outer request. Nothing else is: the outer request is the MCP call, and most of what it carries describes that call.
- The request carries `X-Request-Id`, `X-Mcp-Tool` and, when the client named itself, `X-Mcp-Client`. In your controller, `$request->isMcp()`, `$request->mcpTool()` and `$request->mcpClient()` read them; see [request macros](/reference/php-api#request-macros).
- A route must answer JSON. HTML produces `MCP_BRIDGE_NON_JSON`, and a redirect is reported as a failure naming where it went.
- The JSON your exception handler renders for a validation error, a missing model, an authorisation failure, an HTTP exception or maintenance mode is mapped to a [tool error](/concepts/output-and-errors). The class name of a missing model, or of an enum that has no case for a path value, is removed from the message.
- Terminating middleware does not run for the sub-request, because Laravel's own would flush what the outer request deferred. What a route defers with `defer()` still runs, at the end of the request that carried the tool call.
- Your code can [tell an agent call from a REST call](/reference/php-api#the-facade) without forking a controller.

## Safety is inferred from the verb

`GET` is read-only and idempotent, `PUT` is idempotent, `DELETE` is destructive and idempotent, anything else is a plain write. `DELETE` therefore asks for confirmation by default. A `POST` that destroys data is not inferred as destructive, so say so:

```php
#[McpTool(description: 'Purge archived courses.')]
#[IsDestructive]
#[McpConfirm('Permanently purge every archived course?')]
public function purge(): JsonResponse { /* ... */ }
```

## List endpoints, files and documentation

- A list endpoint becomes a typed, filterable tool. See [list endpoints](/guide/list-endpoints).
- A file rule, such as `file`, `image` or `mimes`, becomes a staged-upload id. See [file uploads](/guide/uploads).
- Scramble and Scribe annotations enrich the schema and can hide a route. See [documentation packages](/guide/documentation-packages).

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `mode` | `opt-in` | Which discovered routes become tools. |
| `sources.route.enabled` | `true` | Switch the whole source off. |
| `discovery.*` | see above | The structural filter. |
| `security.guards` | `['mcp-bridge', 'sanctum']` | Guards handed the authenticated user. |
| `execution.forward_headers` | `['Accept-Language', 'User-Agent']` | Outer request headers copied onto the sub-request. |
| `execution.idempotency.header` | `null` | A header such as `Idempotency-Key` sent to every route that writes. See [a route that takes its own key](/concepts/output-and-errors#a-route-that-takes-its-own-key). |
| `sources.route.withhold`, `sources.route.withhold_input` | `[]` | Fields every route tool withholds from its answer, and from its input. See [withholding fields](#withholding-fields). |
| `routes` | `[]` | Entries keyed by route name. See [three places to declare a route](#three-places-to-declare-a-route). |
