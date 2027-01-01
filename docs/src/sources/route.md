# Routes

A route becomes a tool: list courses, create a draft, publish one. It is the primary source, and the only one that follows the configured [`mode`](/reference/configuration#top-level).

A route already comes with middleware, a guard, a FormRequest and usually a policy, and a tool call goes through all of it. In the default `opt-in` mode you still name each route you serve. What `read-only` and `opt-out` serve is on the [security page](/guide/security#routes-follow-the-mode).

## Three places to declare a route

Put an attribute on the controller action, or on the controller class to cover every action in it. A named route can be declared in configuration or from a service provider instead:

::: code-group

```php [Attribute]
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpConfirm;
use KayedSpace\McpBridge\Attributes\McpTool;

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

`McpBridge::routes()` writes into the `routes` setting, so a module can add its own routes to the application's file.

### Settings, on the action or in an entry

| Setting | On the action or its controller | In `routes.<name>` |
| --- | --- | --- |
| Served | `#[McpTool]` | `'tool' => true` |
| Name, title, description | `#[McpTool(name:, title:, description:)]` | `name`, `title`, `description` |
| Who may call it, beside the route's own checks | `#[McpScope]`, `#[McpAbility]` | `abilities` |
| Confirmation | `#[McpConfirm('Publish now?')]`, `#[IsDestructive]` | `confirm`: `true`, or the message |
| Rate limit | `#[McpRateLimit(10)]` | `rate_limit`: `'10/minute'` |
| How long to expect | `#[McpTimeout(120)]` | None: `sources.route.timeout` is for every route |
| Server | `#[McpGroup('reports')]`, for a server whose `groups` claims it | None: `sources.route.server` is for every route |
| An input's description, example or values | `#[McpParam('note', description:, example:, enum:)]` | None |
| Inputs no agent sends | `#[McpParam('discount', withhold: true)]` | `withhold_input` |
| Keys left out of the answer | `#[McpOutput(withhold: ['margin'])]` | `withhold` |
| Arguments masked in the audit trail | `#[McpParam('note', auditMask: true)]` | [`audit_mask`](/guide/audit-and-events#masking-one-tool-s-arguments) |
| Never served | `#[McpIgnore]` | None: `discovery.exclude` takes patterns |

Scopes and abilities are optional here: add them where a tool should ask for more than its route does. Declared on both the controller and the action, one value such as the name comes from the action, and scopes, abilities and withheld names add up.

### When more than one place declares it

- **One value**, such as the name, the description, the rate limit or the confirmation message, comes from the service provider, then the file, then the attribute.
- **Lists and guards add up.** The route is a tool if any place opts it in, and asks for confirmation if any place asks. `'confirm' => false` does not remove an `#[McpConfirm]`.
- **`#[McpIgnore]` wins** over every opt-in, as does an exclusion in your API documentation.

An entry without `'tool' => true` renames or limits a route and does not opt it in. Entries are read when the manifest compiles, so run `mcp-bridge:cache` after changing one. `mcp-bridge:lint` reports an entry whose route is never found as `MCP_BRIDGE_LINT_UNKNOWN_ROUTE`.

## A controller, as tools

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

| Route | Tool | What the agent sees |
| --- | --- | --- |
| `api.courses.index` | `list_courses` | The two filters and the two sorts, which `ApiQuery` applies to the query as well |
| `api.courses.show` | `get_course` | A required `course` id |
| `api.courses.store` | `create_course` | The rules of `CourseStoreRequest`, as a schema |
| `api.courses.destroy` | `delete_course` | The same id, and a confirmation before it runs |

## What it exposes

A route bound to a controller action, `[CourseController::class, 'index']`, or to an invokable controller. A closure route is never a tool, since it has no attributes and no FormRequest. A route that answers both `PUT` and `PATCH` is one update tool.

It must also pass the filter in `discovery`:

| Key | Default | Keeps a route when |
| --- | --- | --- |
| `prefixes` | `['api']` | Its URI is a prefix, or starts with `prefix/`. |
| `include` | `['*']` | Its URI, name or controller matches a pattern. |
| `exclude` | `['api/*/webhooks/*', 'api/internal/*']` | None of the three matches. No attribute brings it back. |
| `methods` | `GET`, `POST`, `PUT`, `PATCH`, `DELETE` | Its method is listed. `HEAD` and `OPTIONS` are never tools. |
| `domains` | `['*']` | Its host is listed. |
| `middleware` | `[]` | Its middleware matches every pattern listed. |

`*` is everything and an empty list is nothing, but for `middleware`, where an empty list asks for nothing. With `*` in `prefixes` there is no prefix to strip from a name, so `api/v1/courses` becomes `list_api_courses`: list the real prefix, or name the tool.

## Inputs

Path parameters, the FormRequest's rules, your API documentation and the attributes merge into one schema. See [how a schema is built](/concepts/schema).

- **An enum in the path**, such as `CourseStatus $status` for `{status}`, lists its values. A `where` constraint or `#[McpParam('status', enum: ['draft', 'published'])]` shortens the list. The attribute changes what the agent is told, not what the route accepts. A parameter bound with `Route::bind()` has no list.
- **Rules that read the record or the user**, such as a `unique` rule that ignores its own row, are read with a blank record and a blank user. See [rules that need request state](/concepts/schema#rules-that-need-request-state).
- **A list endpoint** takes typed filters, sorts and pages. See [list endpoints](/guide/list-endpoints).
- **A file rule**, such as `file`, `image` or `mimes`, takes the id of a file sent first. See [file uploads](/guide/uploads).
- **Scramble and Scribe** annotations enrich the schema, and can hide a route. See [documentation packages](/guide/documentation-packages).

A parameter typed as a user model is a record like any other, under the route's own authorisation: the [user parameter](/sources/action#user-parameters) rule of jobs and actions does not apply.

## Withholding fields

Keep a field of the answer from agents, or refuse one they send. Name it for one route, or for every route tool:

::: code-group

```php [Attribute]
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool]
#[McpOutput(withhold: ['margin'])]
#[McpParam('discount', withhold: true)]
public function store(InvoiceStoreRequest $request) { /* ... */ }
```

```php [One route, in configuration]
'routes' => [
    'api.v1.invoices.store' => [
        'withhold' => ['margin'],
        'withhold_input' => ['discount', 'lines.*.price'],
    ],
],
```

```php [Every route]
'sources' => [
    'route' => [
        'withhold' => ['internal_notes'],
        'withhold_input' => ['owner_id'],
    ],
],
```

:::

Every place adds to the others. The names in configuration are read on every call, so one added there holds before the manifest is cached again.

**Output.** A withheld key is removed at any depth, from `included`, `meta` and `pagination` too. `margin` is the exact name, and `customer.address` is the `address` inside `customer`, as in [`security.withhold`](/guide/audit-and-events#withholding).

- Withholding `meta` takes the `pagination` read from it along, and withholding a JSON:API relationship takes the records it pointed at out of `included`.
- It does not touch the input. A list still takes `filter.margin` if the route allows it, which tells the value a row at a time: withhold that input as well.
- The advertised output schema still names a key that `#[McpOutput(fields:)]` or API documentation lists. Leave it out of `fields` too.
- An error answer is not shaped: its `message` and `errors` reach the agent as the route wrote them.

**Input.** A withheld field is left out of the schema, and refused by name with a `422` when an agent sends it anyway.

- A field of a list's items, `lines.*.price` or `lines.price`, takes the whole `lines` list out, since an agent's list could not keep the values it never saw.
- A required field that is withheld makes every call fail the route's validation. Fill it in the controller, or with [`security.fill_from_auth`](/reference/configuration#security) when it is the acting user.
- On a tool that asks for confirmation, the refusal comes when the confirmed call runs.

## How a route tool runs

`RouteExecutor` builds a request for the route's URI and verb and hands it to the HTTP kernel. Path inputs go into the path, those of a read into the query string, those of a write into a JSON body. The global middleware, the route's middleware, the FormRequest and the policies all run, and an exception reaches your exception handler, as for a REST client.

What the request carries:

- **The outer scheme, host and IP address**, so a URL the route builds points at the application, and a throttle by address sees the agent. From a console the host is `app.url`.
- **The signed-in user**, on each guard in `security.guards` and, with `security.route_guards` on, each guard the route's `auth:` middleware names whose provider model is the user's. The outer `Authorization` header is forwarded.
- **The headers in `execution.forward_headers`**, `Accept-Language` and `User-Agent` by default, and no other.
- **`X-Request-Id`, `X-Mcp-Tool`** and, when the client names itself, `X-Mcp-Client`. Read them with [`$request->isMcp()`, `mcpTool()` and `mcpClient()`](/reference/php-api#request-macros), or [tell an agent call apart anywhere](/reference/php-api#the-facade).

Path parameters:

- One that agents never see, such as `user_id` in `people/{user_id}/orders`, is the signed-in person's id when [`security.fill_from_auth`](/reference/configuration#security) or `fromAuth: true` hides it. On a tool about someone else, declare `#[McpParam('user_id', fromAuth: false)]` and let its policy decide. A parameter hidden any other way refuses the tool at compile, since nothing would fill it.
- A value that is missing or empty, or holds a `.` or `..` segment, answers `MCP_BRIDGE_VALIDATION`.
- A call reaches the tool's own route or none. `all` sent for `parcels/{parcel}` is the address `parcels/all`: when that is another route, the call answers `MCP_BRIDGE_NOT_FOUND` and nothing runs.

The answer:

- It must be JSON. HTML answers `MCP_BRIDGE_NON_JSON`, and a redirect is a failure that names where it went.
- A validation error, a missing model, a refusal, an HTTP exception and maintenance mode become a [tool error](/concepts/output-and-errors), without the class name of a model or an enum.
- Terminating middleware does not run for this request. What the route defers with `defer()` runs at the end of the request that carried the call.

## Safety

The verb decides:

| Verb | Tool |
| --- | --- |
| `GET` | Read only, idempotent |
| `PUT` | Idempotent |
| `DELETE` | Destructive, idempotent: asks for confirmation by default |
| Any other | A plain write |

A `POST` that destroys data says so:

```php
#[McpTool(description: 'Purge archived courses.')]
#[IsDestructive]
#[McpConfirm('Permanently purge every archived course?')]
public function purge(): JsonResponse { /* ... */ }
```

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `mode` | `opt-in` | Which of the routes found become tools. |
| `sources.route.enabled` | `true` | Switches the source off. |
| `sources.route.withhold`, `sources.route.withhold_input` | `[]` | [Fields](#withholding-fields) every route tool leaves out of its answer, and takes from no agent. |
| `sources.route.rate_limit`, `timeout`, `server` | unset | The default of every route tool. |
| `routes` | `[]` | [Entries](#three-places-to-declare-a-route) by route name. |
| `discovery.*` | [above](#what-it-exposes) | Which routes are found. |
| `security.guards` | `['mcp-bridge', 'sanctum']` | Guards handed the signed-in user. |
| `execution.forward_headers` | `['Accept-Language', 'User-Agent']` | Headers copied from the outer request. |
| `execution.idempotency.header` | `null` | A header such as `Idempotency-Key`, sent to every route that writes. See [a route that takes its own key](/concepts/output-and-errors#a-route-that-takes-its-own-key). |
