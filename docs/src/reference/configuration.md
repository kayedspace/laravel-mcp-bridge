# Configuration

The package configuration is named `mcp-bridge`. The provider merges its defaults automatically, so publish it only when your application should own the file:

```bash
php artisan vendor:publish --tag=mcp-bridge-config
```

Every row says when the key is read:

- **Compile time.** Read when the manifest is compiled, so run `php artisan mcp-bridge:cache` after changing it, or clear the cached manifest.
- **Call time.** Read on every call or connection, so a change applies to the next one.
- **Boot.** Read when the application boots and registers the endpoints.
- **Command.** Read by the Artisan command that uses it, when it runs.

The server version sent to clients is the installed package version as Composer records it. There is no configuration key for it.

## Top level

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` (`MCP_BRIDGE_ENABLED`) | `true` | Master switch: `false` registers no server endpoint. Boot. |
| `mode` (`MCP_BRIDGE_MODE`) | `opt-in` | How routes are exposed: `opt-in`, `opt-out` or `read-only`. Compile time. |
| `tool_search_threshold` | `40` | Tool count per server past which clients get a search tool pair, or `0` for never. Call time. |
| `local` (`MCP_BRIDGE_LOCAL`) | `false` | Also serves every server over stdio through `mcp:start`. Boot. |

`mode` applies to routes only, and an unknown value behaves as `opt-in`. See [the security model](/guide/security#routes-follow-the-mode). Past the threshold, the flat tool list is replaced by `laravel/mcp`'s `search_tools` and `execute_tools`. Turn `local` on together with `security.local_actor`, because a subprocess carries no token. See [over stdio](/guide/connecting-clients#over-stdio).

## servers

Each entry becomes an MCP endpoint. See [servers and modules](/guide/servers-and-modules).

`groups` and `sources` decide which server a tool lands on, at compile time, in the order given in [where a tool lands](/guide/servers-and-modules#where-a-tool-lands). With the shipped values, route tools land on `default` and every other source's tools on `ops`. `prompts` entries that are not `laravel/mcp` `Prompt` classes are dropped.

| Key | Default | Effect |
| --- | --- | --- |
| `servers.<key>.path` | `/mcp` (`default`), `/mcp/ops` (`ops`) | The endpoint URL, and a server with none is skipped. Boot. |
| `servers.<key>.name` | `APP_NAME` plus " API" or " Operations" | The name sent to clients. Call time. |
| `servers.<key>.instructions` | `null` | Text sent to clients at `initialize`. `null` generates it from what the server serves (see [what the agent is told](/guide/ai-agents#what-the-agent-is-told)), a string replaces it, `false` sends none. Call time. |
| `servers.<key>.middleware` | `['auth:mcp-bridge', 'throttle:mcp']` (`default`); `['auth:mcp-bridge', 'throttle:mcp-ops']` (`ops`) | The endpoint's middleware, where authentication lives. Boot. |
| `servers.<key>.groups` | `['*']` (`default`), `['ops']` (`ops`) | Groups this endpoint claims: a tool carrying one, from `#[McpGroup]` or its documentation, is served here before its source's or module's server is consulted. `*` claims nothing. Compile time. |
| `servers.<key>.sources` | `['route', 'resource']` (`default`); `['command', 'job', 'action', 'model', 'filament', 'remote', 'openapi']` (`ops`) | The sources this server serves, for a tool not placed by `sources.<key>.server` or a group (compile time). Also decides whether the server offers the four fixed resources (call time). The `records` template is the exception: it is offered by any server that carries a model `get` tool, whatever its `sources` says, when `sources.resource.expose` names `records` or `*`. With the shipped values that is `ops`. |
| `servers.<key>.prompts` | `[]` | `Prompt` classes served as they are. Call time. |
| `servers.<key>.tools` | `[]` | Your own `laravel/mcp` `Tool` classes, served as they are beside the generated tools. An entry that is not a `Tool` is dropped. Call time. |
| `servers.<key>.resources` | `[]` | Your own `laravel/mcp` `Resource` classes, served as they are. An entry that is not a `Resource` is dropped. Call time. |
| `servers.<key>.page_size` | `null` | How many tools, resources or prompts one page of the server's lists has, from 1 to 50. `null` is `laravel/mcp`'s 15. A client that asks for a size of its own gets that one, up to 50. See [the size of a page](/guide/servers-and-modules#the-size-of-a-page). Call time. |
| `servers.<key>.max_tools` | `null` | The most tools this server may hold. Past it `mcp-bridge:lint` reports an error and `mcp-bridge:doctor` fails, and every tool is still served. `null` is no limit, and a value that is not a whole number fails both. See [a limit on the number of tools](/guide/servers-and-modules#a-limit-on-the-number-of-tools). Command. |
| `servers.<key>.oauth` | `null` | The server's own OAuth sign-in through Passport: `['guard' => 'staff', 'login' => '/staff/login']`, the session guard a person approves a client on, required, and the route name or address a guest is sent to, `null` for the application's own sign-in page. A token approved here works on this server only, and the server takes no OAuth token approved elsewhere. Needs `passport.guard` set to `null` and `EnsureMcpAccess` in `passport.middleware`. `null` keeps Passport's one sign-in. See [a sign-in per server](/guide/users-agents#a-sign-in-per-server). Call time. |

## discovery

The structural filter for routes. See [routes](/sources/route#what-it-exposes).

Every allowlist here reads the same way: `*` is everything and an empty list is nothing, so a list never grants more than it says. `exclude`, `deny` and `except` lists are the other kind and take away from what was granted.

| Key | Default | Effect |
| --- | --- | --- |
| `discovery.prefixes` | `['api']` | URI prefixes considered; `*` is any. Also stripped from derived tool names. Compile time. |
| `discovery.include` | `['*']` | A route's URI, name or controller must match one of these `Str::is` patterns. Compile time. |
| `discovery.exclude` | `['api/*/webhooks/*', 'api/internal/*']` | A match on URI, name or controller removes the route before any attribute is read, so `#[McpTool]` cannot bring it back. Compile time. |
| `discovery.methods` | `['GET', 'POST', 'PUT', 'PATCH', 'DELETE']` | HTTP methods considered; `*` is any. Compile time. |
| `discovery.domains` | `['*']` | Hosts to discover from; `*` is every host. Compile time. |
| `discovery.middleware` | `[]` | Middleware a route must carry to be discovered, matched against the names the router reports: `auth:sanctum` is exact and `auth:*` is any guard. Every pattern listed has to match, which makes it the cheapest way to say nothing unauthenticated becomes a tool. Compile time. |
| `discovery.strip_version` | `true` | Drops `v1`-style segments from derived names. Compile time. |
| `discovery.cache` (`MCP_BRIDGE_CACHE`) | `true` | Reads `bootstrap/cache/mcp-bridge.php` when there is one. Without one, or with this off, the manifest is compiled on first use and kept for the life of the process, once per worker under Octane or stdio. Off is for local development. `mcp-bridge:doctor` treats a missing file as a problem in production while this is on. Call time. |
| `discovery.respect_docs_exclusions` | `true` | Keeps routes excluded from your Scramble or Scribe docs out of the tool list. Compile time. |

## sources

Each source has an `enabled` flag, read at compile time. See [the sources](/sources/). Every source also accepts `server`, `timeout` and `rate_limit`, which the compiler reads for every source, and only `command` and `job` ship with a `server`; the others are placed by the servers' `sources` lists, as [where a tool lands](/guide/servers-and-modules#where-a-tool-lands) describes.

`rate_limit` may also be one limit for reads and one for changes, `['read' => '60/minute', 'write' => '10/minute']`, chosen by whether the tool compiles read only. A kind left out has no limit from this setting. A member that is not a rate, or a key other than `read` and `write`, refuses the tools it would have limited with `MCP_BRIDGE_INVALID_RATE_LIMIT`, naming `sources.<name>.rate_limit.read` or `.write`.

`timeout` is the default for a tool without `#[McpTimeout]`, and it reaches neither the description nor the lint. It sets how long a retry with the same idempotency key is told to wait for the first call before it is told to check the work, and for an OpenAPI tool whose document block sets no `timeout` it is the HTTP client's timeout. It interrupts no in-process call. The tables below name the source in the heading, so a key is written without its `sources.<name>.` prefix.

### sources.route

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `true` | Turns the route source on. Compile time. |
| `withhold` | `[]` | Keys removed from every route tool's answer, at any depth and from `included` and `meta`, matched as `security.withhold` matches. A route's own `routes.<name>.withhold` and `#[McpOutput(withhold:)]` add to it. See [withholding fields](/sources/route#withholding-fields). Call time. |
| `withhold_input` | `[]` | Input fields no route tool takes from an agent, by path (`owner_id`, or `lines.*.price` or `lines.price` for a field of a list's items): hidden from the input, refused by name when sent. A field of a list's items takes the whole list out. A route's own `routes.<name>.withhold_input` and `#[McpParam(withhold: true)]` add to it. See [withholding fields](/sources/route#withholding-fields). Compile time and call time. |

### sources.command

`deny` adds patterns to the built-in floor in `CommandFilter::ALWAYS_DENY`, which emptying it cannot lift, and `allow_denied` is the only escape hatch, one command name at a time. `rate_limit` is per tool and per actor, in the format `N/second`, `N/minute`, `N/hour`, or a window such as `N/30seconds` or `N/5minutes`. A value in any other form refuses the tool with `MCP_BRIDGE_INVALID_RATE_LIMIT` rather than serving it unlimited, and an empty string is no limit.

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `false` | Turns the command source on. Compile time. |
| `server` | `ops` | The server command tools go to, unless a server's `groups` claims the tool's `#[McpGroup]`. Compile time. |
| `namespaces` | `['*']` | Allowlist of command namespaces; `*` is any, `[]` is none. Compile time. |
| `deny` | `[]` | Extra deny patterns. Compile time. |
| `allow_denied` | `[]` | Command names let through the deny list. Compile time. |
| `destructive_by_default` | `true` | Commands start out destructive; `#[IsDestructive(false)]` or `#[IsReadOnly]` on the command says otherwise. Compile time. |
| `timeout` | `60` | Seconds a command tool without `#[McpTimeout]` is expected to take, after which a retry with the same idempotency key is told to check the work instead of wait. Compile time. |
| `rate_limit` | `'5/minute'` | Default per-tool, per-actor limit; `#[McpRateLimit]` on the command overrides it. Compile time. |
| `capture_output` | `true` | Returns what the command printed. Call time. |
| `output_tail_lines` | `20` | Lines of output kept in a failure message. Call time. |
| `stream_output` | `true` | Sends each printed line as a progress notification while the command runs, when the client sent a progress token. Call time. |

### sources.job

`reauthorize` asks again when a queued job runs: the kill switch, the `accessMcp` gate, the token the job was queued with, the person's scopes and the Gate, so taking any of them away [stops queued work](/sources/job#authority-outlives-dispatch). `paths` globs are expanded.

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `false` | Turns the job source on. Compile time. |
| `server` | `ops` | The server job tools go to, unless a server's `groups` claims the tool's `#[McpGroup]`. Compile time. |
| `queue` | `mcp-bridge` | The queue agent-dispatched jobs go to; `#[McpQueue]` on the job overrides it. Call time. |
| `paths` | `['app/Jobs']` | Where job classes are scanned. Compile time. |
| `timeout` | `30` | Seconds a job tool without `#[McpTimeout]` is expected to take, after which a retry with the same idempotency key is told to check the work instead of wait. Compile time. |
| `reauthorize` | `true` | Asks again, when the job runs, whether its agent may still have it. Call time. |
| `status_ttl` | `24h` | How long `job_status` can answer for a queued job. Call time. |

### sources.action

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `false` | Turns the action source on. Compile time. |
| `paths` | `['app/Actions']` | Where action classes are scanned. Compile time. |

### sources.model

Turning `require_policy` off removes the per-record check.

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `false` | Turns the model source on. Compile time. |
| `operations` | `['list', 'get']` | Which of `list`, `get`, `create`, `update`, `delete` become tools; `[]` is none. `#[McpTool(operations:)]` on a model narrows this list for that model and never widens it. Compile time. |
| `require_policy` | `true` | Requires a policy method per operation (compile time), asked per record (call time). |
| `paths` | `['app/Models']` | Where model classes are scanned. Compile time. |

### sources.filament

See [Filament resources](/sources/filament). Each resource entry takes `scopes`, `abilities`, `panel`, `confirm`, `rate_limit`, `preview`, `withhold`, `withhold_input` and `exclude`, described there. A resource can declare the same on its class with attributes, an action entry with `#[McpAction]`, and a list of related records with the attributes of the class that shows them; an entry here adds to them, as described in [declaring on the resource](/sources/filament#declaring-on-the-resource). The resource's table and infolist are read at compile time and stored as field names; the query, the policy checks and the panel's guard are asked on every call.

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `false` | Turns the Filament source on. Needs `filament/filament`. Compile time. |
| `panel` | `null` | The panel resources are read through unless an entry names its own; `null` is Filament's default panel. A list of panel ids, such as `['admin', 'support']`, serves [several panels](/sources/filament#several-panels); an empty list is no panel. Resolved at compile time and stored with each tool. |
| `panel.<id>` | none | A panel of the list written as its id keyed to an array: its own `expose`, `authority`, `scopes`, `rate_limit`, `confirm_changes`, `files`, `prefix`, `group` and `tenancy`, each described in [a panel's own settings](/sources/filament#a-panel-s-own-settings). What it leaves out is the key of the same name in this table, except `tenancy`, which only a panel's own entry sets. Compile time; `tenancy` is also read on every call. |
| `panel.<id>.expose` | Inherits `expose` | `all` serves the panel's resources and actions; every other value is `listed`. Compile time. |
| `panel.<id>.authority` | Inherits `authority` | Under `all`, `resource` asks this panel's resource for the default ability; every other value is `policy`. Compile time, with the ability checked when listing and calling. |
| `panel.<id>.scopes.read`, `panel.<id>.scopes.write` | Inherits each source scope | Default scopes for this panel's reads and actions under `all`. A resource or action's own scopes take precedence. Compile time. |
| `panel.<id>.rate_limit` | Inherits `rate_limit` | One rate or a map of `read` and `write` rates for this panel. A tool's entry or `#[McpRateLimit]` takes precedence. An invalid setting refuses the panel's tools. Compile time. |
| `panel.<id>.confirm_changes` | Inherits `confirm_changes` | Whether this panel's creates, edits and actions ask first. A tool's own `confirm` takes precedence. Compile time. |
| `panel.<id>.files` | Inherits `files` | Whether agents may send files to this panel's forms. Compile time, and call time for switching it off. |
| `panel.<id>.prefix` | Panel id after the first panel; empty for the first | The word before the model in the tool name, such as `desk` in `filament_list_desk_orders`. An empty string gives bare names. Compile time. |
| `panel.<id>.group` | No additional groups | A group or list of groups added to every tool of the panel, beside the resource's `#[McpGroup]`. A server can claim them through `servers.<key>.groups`. Compile time. |
| `panel.<id>.tenancy` | `false` | Only `true` serves a panel with tenancy. Requires `ResolvesTenant`, whose answer must be the key of that panel's tenant model. A panel requiring a tenant subscription is refused. Checked at compile time, when listing and on every call; a missing tenant or a person its `canAccessTenant()` refuses gets no tools. See [a panel with tenancy](/sources/filament#a-panel-with-tenancy). |
| `panel_names` | `[]` | Panel id to the words a tool description uses for that panel, such as `['admin' => 'the back office']`: "Read one order by its id, with what the back office shows on its page." A panel not listed is "the `<id>` panel". Compile time. |
| `expose` | `'listed'` | `listed` serves only the resources, lists of related records and actions listed below. `all` serves every resource on each panel `panel` names, and every list of related records and every action its pages offer, less what an entry excludes, each behind `scopes` and its model policy, as described in [serving the whole panel](/sources/filament#serving-the-whole-panel). Any other value is `listed`. Compile time. |
| `authority` | `'policy'` | Under `expose = all`, the ability a tool takes when its entry names none. `policy` asks the model policy (`viewAny,<Model>`, `create,<Model>`). `resource` asks the resource itself, as the person inside its panel: `mcp-bridge.canAccess,<Resource>` (`Resource::canAccess()`), and for a create `mcp-bridge.canCreate,<Resource>` (`canAccess()` and `canCreate()`). A resource with no answer of its own, neither an override nor a policy method, is refused. A list of related records needs both models' `viewAny`, or an answer of its own beside the resource's. Any other value is `policy`. See [authority from the resource](/sources/filament#authority-from-the-resource). Compile time; the abilities are asked on every call. |
| `scopes` | `['read' => null, 'write' => null]` | Under `expose = all`, the scope a list, a get or a list of related records (`read`) or an action (`write`) takes when its entry names none. Unset, those tools are refused and `mcp-bridge:lint` reports `MCP_BRIDGE_LINT_FILAMENT_SCOPE`. Not read under `listed`. Compile time. |
| `resources` | `[]` | Resource classes, each keyed to its `scopes`, `abilities` and optional `panel`, `confirm`, `rate_limit`, `preview`, `withhold`, `withhold_input` and `exclude`. A resource without both `scopes` and `abilities` is refused, unless `expose` is `all`, which supplies them. Compile time, except `withhold`, which is also read when a preview is. |
| `relations` | `[]` | Resource classes, each keyed to `'view:<relationship>'` or `'edit:<relationship>'` for the table of a relation manager, or `'<page>:table'` for that of a page that manages related records, `=> ['scopes' => [...], 'abilities' => [...]]`, and each entry may also carry `withhold`, `confirm`, `rate_limit` and `exclude`. Each becomes a tool that lists one record's related records. Under `listed`, an entry without both `scopes` and `abilities` is refused; under `all`, an entry overrides or excludes one the panel shows. See [related records](/sources/filament#related-records). Compile time. |
| `actions` | `[]` | Resource classes, each keyed to `'<page>:<action>' => ['scopes' => [...], 'abilities' => [...]]`, where `<page>` is `index`, `edit`, `view` or `table`, or the entry is `create:create`, `edit:save`, `<page>:<relationship>:<action>` for a relation manager's action, or `<page>:<action>` and `<page>:table:<action>` for a page that manages related records, and each entry may also carry `confirm`, `rate_limit`, `preview`, `accept_secrets`, `withhold_input` and `exclude`. Under `listed`, only the actions listed become tools, each with its own authority, never the resource's, and an entry without both `scopes` and `abilities` is refused. Under `all`, an entry overrides or excludes one the panel offers. See [actions](/sources/filament#actions). Compile time. |
| `actions.<Resource>.<entry>.accept_secrets` | `[]` | Form fields this action may take although they are secrets: a field marked `password()`, or named by `security.redact` or `security.withhold`. Without it such an action is refused. What an agent sends for one is masked in the audit trail. See [secret fields](/sources/filament#secret-fields). Compile time and call time. |
| `resources.<Resource>.withhold_input`, `actions.<Resource>.<entry>.withhold_input` | `[]` | Form fields an agent never fills, by path (`meeting_url`, or `slots.room` or `slots.*.room` for a field of a `Repeater`'s items): left out of the input, refused by name when sent, and left at the form's own value, so an edit keeps what is saved. A `Repeater` whose items hold one is left out of the input too, and refused when sent. The resource's names reach every action of it, and on a relation manager or a related page the related resource's do too: the one it names in `$relatedResource`, or else the panel's resource for its relationship's model. A form with no record that requires such a field is refused. See [fields an agent never fills](/sources/filament#fields-an-agent-never-fills). Compile time and call time. |
| `rate_limit` | `null` | A limit such as `30/minute` for every Filament tool whose entry sets none, or `['read' => ..., 'write' => ...]` for one per kind (call time, compiled per tool). |
| `confirm_changes` | `false` | Every Filament tool that changes something, a create, an edit or an action, asks for a confirmation, and no read does. An entry or `#[McpAction]` with a `confirm` of its own wins. Any value that is not empty turns it on. See [every change asks first](/sources/filament#every-change-asks-first). Compile time. |
| `files` | `false` | `true` makes a form's file fields inputs that take the `upload_id` of a file sent first; any other value leaves a form that asks for a file refused unless `withhold_input` names the field. A field inside a list, or in a form built per record, takes none. See [files](/sources/filament#files). Compile time, and call time for switching it off. |
| `modal_in_confirmation` | `false` | A confirmation also states the action's custom `modalHeading()` and its `modalDescription()`, worked out for the record as the caller. Off by default, since `withhold` and `redact` cannot reach a sentence. A confirmation of an action with a time field names the zone each time is read in, `time_zones`, whatever this says. See [destructive actions](/sources/filament#destructive-actions). Call time. |

### sources.resource

`scopes` is checked both when listing and when reading. `*` leaves the `app://` resources open to any authenticated caller, and an empty list grants nobody.

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `true` | Serves app resources. Call time. |
| `expose` | `['routes', 'schema']` | Which of `routes`, `schema`, `schedule`, `config`, `records` are served; `*` is all five, `[]` is none. `records` is a template served on every server that carries a model `get` tool, whatever that server's `sources` says. Call time. |
| `scopes` | `['*']` | Scopes a token must hold to list or read the resources; `*` is any authenticated caller, `[]` is nobody. Call time. |

### sources.remote

See [remote servers](/sources/remote).

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `false` | Turns the remote source on. Compile time. |
| `servers` | `[]` | Remote servers, keyed by name. The tool lists are fetched at compile time; the URL and credential are read again on every call. |

### sources.openapi

See [OpenAPI documents](/sources/openapi). Each document block takes `spec`, `base_url`, `token`, `headers`, `timeout`, `scopes`, `abilities`, `only`, `except` and `prefix`, described there.

| Key | Default | Effect |
| --- | --- | --- |
| `enabled` | `false` | Turns the OpenAPI source on. Compile time. |
| `documents` | `[]` | OpenAPI documents, keyed by name. The document is read at compile time; `base_url`, `token`, `headers` and `timeout` are read again on every call. |

## modules

See [modules](/guide/servers-and-modules#modules).

`directories` is for the `directories` locator: each directory its globs match is a module named after itself. `grouping` is `module` or `none`: `module` labels a tool with its module as a group, and `none` adds none. Every key here is read at compile time.

| Key | Default | Effect |
| --- | --- | --- |
| `modules.enabled` | `true` | Detects modules. Compile time. |
| `modules.locators` | `['nwidart', 'path-repositories', 'directories']` | Which locators to ask; `*` is all, `[]` is none. Compile time. |
| `modules.directories` | `[]` | Globs of directories that are each a module. Compile time. |
| `modules.only` | `['*']` | Restricts to these modules; `*` is every module found, `[]` is none. Compile time. |
| `modules.except` | `[]` | Skips these modules; `*` skips them all. Compile time. |
| `modules.grouping` | `module` | `module` labels a tool with its module as a group; `none` adds no group. A `#[McpGroup]` on the tool replaces the module group. Compile time. |
| `modules.per_module_servers` | `false` | Gives each module its own server, named after the lower-cased module. Compile time. |
| `modules.always_prefix_module` | `false` | Prefixes every module tool's name with the snake-cased module name. Compile time. |

## execution

`forward_headers` is an allowlist, because the outer request is the MCP call and most of what it carries describes that call. Idempotency exists because an agent that never saw an answer retries, and a retry must not do the work twice; see [retries and idempotency keys](/concepts/output-and-errors#retries-and-idempotency-keys).

| Key | Default | Effect |
| --- | --- | --- |
| `execution.forward_headers` | `['Accept-Language', 'User-Agent']` | Headers copied from the outer request onto the sub-request a route tool makes. Call time. |
| `execution.middleware` | `[]` | Classes with `handle(ToolCall $call, Closure $next): ToolResult`, run in order after the gate has allowed a call and before the source runs it. A middleware that returns a result instead of calling `$next` stops the call, recorded as a refusal. A listed class that does not exist stops every call with `MCP_BRIDGE_SERVER_ERROR` naming the class, and `mcp-bridge:doctor` reports it. See [middleware around a call](/reference/php-api#middleware-around-a-call). Call time. |
| `execution.idempotency.enabled` | `true` | Offers every tool that is not read-only an `idempotency_key` input, bound to the tool, the actor and the arguments. Compile time. |
| `execution.idempotency.ttl` | `24h` | How long a key's successful answer is remembered. A failed call releases its key. Call time. |
| `execution.idempotency.header` | `null` | A header every route tool that is not read-only sends to its route, such as `'Idempotency-Key'`, for an API that requires its own: a UUID made from the agent's `idempotency_key` and the call, the same on a retry, or the call's request id when the agent sent no key. Set last, so neither input nor `forward_headers` can choose it; a documented header of that name is hidden from the input (compile time). See [a route that takes its own key](/concepts/output-and-errors#a-route-that-takes-its-own-key). Call time. |

## schema

| Key | Default | Effect |
| --- | --- | --- |
| `schema.rule_mappers` | `[]` | `MapsRules` classes asked before the built-in rule mapping. Compile time. |
| `schema.context` | `null` | A `ProvidesSchemaContext` class, resolved from the container and run around every reading of a FormRequest's or data object's rules, and around the Filament source's reading of its resources, where an application starts what its rules need, such as a stand-in tenant. See [rules that need request state](/concepts/schema#rules-that-need-request-state). Compile time. |
| `schema.openapi` | `null` | An OpenAPI 3 document a route tool takes its inputs from when its validation rules are empty or could not be read: `scramble` for the document `dedoc/scramble` generates, or a file path or URL, JSON or YAML. Ignored when it is `scramble` and Scramble is not installed; `mcp-bridge:doctor` reports a document it cannot read. See [the OpenAPI fallback](/concepts/schema#the-openapi-fallback). Compile time. |

A mapper lets an application say what its own validation rule means, instead of the rule becoming a note saying no schema can express it.

## naming

See [naming and grouping](/concepts/naming).

| Key | Default | Effect |
| --- | --- | --- |
| `naming.pattern` | `{verb}_{resource}` | Tool name order, where `{resource}_{verb}` flips it. Compile time. |
| `naming.style` | `snake` | Name casing: `snake`, `camel` or `kebab`. Compile time. |
| `naming.verbs` | `index: list`, `show: get`, `store: create`, `update: update`, `destroy: delete` | Maps resource actions to verbs. A Filament action is named for itself, never through this map. Compile time. |
| `naming.source_prefixes` | `['model' => 'model', 'filament' => 'filament']` | A prefix for every derived name a source produces, keyed by source, joined in `naming.style`: `model_get_course`, `filament_list_tickets`. A name from `#[McpTool(name: ...)]` is never prefixed, and an empty string turns a source's prefix off. See [source prefixes](/concepts/naming#source-prefixes). Compile time. |

## query

The query layer for list endpoints. See [list endpoints](/guide/list-endpoints).

`max_includes` stops an agent loading a whole relation tree. `max_include_depth` counts dots: `lessons.author` is two, `lessons.author.company` is three.

| Key | Default | Effect |
| --- | --- | --- |
| `query.enabled` | `true` | Reads allowed filters, sorts, includes and fields at all. Compile time. |
| `query.read_chains` | `true` | Reads fluent Spatie `QueryBuilder` chains by static analysis. Compile time. |
| `query.max_includes` | `3` | Includes allowed per call. Compile time. |
| `query.max_include_depth` | `2` | Deepest include allowed. Compile time. |

## protocol

Turning `cache_hints.enabled` off sends a zero lifetime. `scope` set to `public` is downgraded to `private` as soon as any tool on the server declares a scope or ability.

| Key | Default | Effect |
| --- | --- | --- |
| `protocol.cache_hints.enabled` | `true` | Tells clients how long they may reuse a list. Call time. |
| `protocol.cache_hints.ttl` | `5m` | How long a client may reuse a list. Call time. |
| `protocol.cache_hints.scope` | `private` | Whether a cached list may be shared. Call time. |

## output

How a successful result is shaped. See [output and errors](/concepts/output-and-errors). All **at call time**.

`max_items` also caps the page size offered to the agent, which is part of the schema and so read at compile time as well. `token_budget` drops rows from a list until it fits, at roughly four bytes a token, and one row always survives. With `structured` on, the text carries the summary line and then the same data as JSON, so turning it off costs a client parsing convenience rather than the result.

| Key | Default | Effect |
| --- | --- | --- |
| `output.max_items` | `25` | Most items returned from a list, and the largest `per_page` a list tool offers. `#[McpOutput(maxItems:)]` overrides both for one tool. |
| `output.max_string` | `2000` | Longer strings are truncated. |
| `output.token_budget` | `8000` | Row budget for a list, or `0` for none. |
| `output.drop_nulls` | `true` | Removes keys whose value is `null`. A `null` inside a list stays, since it holds an item's place. |
| `output.structured` | `true` | Sends `structuredContent` as well as the text. |
| `output.jsonapi` | `false` | Flattens a JSON:API document's resources to `{id, ...attributes}`, with each related record inlined where the document included it and its id otherwise. See [JSON:API](/concepts/output-and-errors#json-api). |

## security

See [the security model](/guide/security). Each row says whether it is read at compile time or **at call time**.

Two strategies for `auth` exist because two kinds of thing connect: a person acting as themselves, and a server-to-server agent whose work is nobody's personal action. For OAuth, point the server's middleware at Passport's guard and bind [`GrantsMcpScopes`](/guide/security#scope-levels), since an OAuth token holds only `mcp:use`.

| Key | Default | Effect |
| --- | --- | --- |
| `security.destructive` | `confirm` | `confirm` asks first, `allow` runs unasked, `deny` never exposes. `#[McpConfirm]` forces confirmation on one tool whatever this says; under `deny`, only `#[IsDestructive(false)]` lets a tool through. Compile time. |
| `security.expose_error_details` | `false` | Appends the exception message to a server error. Leave it off outside local development. Call time. |
| `security.auth` | `passthrough` | `passthrough` runs each call as the token holder; `service-account` runs every call as `service_account`. Call time. |
| `security.service_account` | `null` | Id or email of the real user `service-account` runs as. When it does not resolve, the call is refused rather than falling back to the token holder. Call time. |
| `security.local_actor` (`MCP_BRIDGE_LOCAL_ACTOR`) | `null` | Id or email of the user a stdio call runs as. Read only for a server started with `mcp:start` and only when nothing authenticated the caller, so it never widens an HTTP surface; not read under `service-account`. With `local` on and this unset, every stdio call is refused. Call time. |
| `security.require_policy` | `false` | Refuses any write tool whose bound model has no policy, route tools included. Stricter than Laravel's own default, and worth it for an endpoint agents reach. Compile time. |
| `security.fill_from_auth` | `['user_id', 'created_by']` | Fields hidden from the agent because the application fills them, on every source. A create fills them with the actor's id, an update leaves them, a route's path parameter is filled on every method, and a remote or OpenAPI tool drops them, or is refused when its path needs one. `#[McpParam(name, fromAuth: true)]` adds a field for one tool and `fromAuth: false` exempts one. Compile time. |
| `security.guards` | `['mcp-bridge', 'sanctum']` | Guards handed the user when a route tool runs. Call time. |
| `security.route_guards` | `false` | Also hands the user to the guards a route's own `auth:` middleware names, directly or through a group, when the guard's provider model is the user's. Off because for a guard such as `auth:admin` over the same users table, being signed in is the privilege. Call time. |
| `security.require_scope_for_non_http` | `true` | Non-route candidates must declare `#[McpScope]` and `#[McpAbility]`. Do not turn it off. Compile time. |
| `security.default_scopes` | `null` | `['read' => 'mcp:read', 'write' => 'mcp:write']` gives every tool that declares no `#[McpScope]` the read or the write scope, by its compiled read-only hint. It never counts as the scope a non-route tool must declare itself. Set without a non-empty `read` and `write`, the tools it would scope are refused with `MCP_BRIDGE_INVALID_DEFAULT_SCOPES`. See [scope levels](/guide/security#scope-levels). Compile time. |
| `security.confirm_handle_ttl` | `5m` | How long a confirmation handle is good for. Call time. |
| `security.redact` | `['password', 'token', 'secret', 'national_id']` | Keys containing one of these, ignoring case, are removed from output and masked in the audit (call time), and a model column containing one is left out of the model source's filters, sorts and writes, and a Filament field out of the fields, filters and sorts its tools name (compile time). See [redaction](/guide/audit-and-events#redaction). |
| `security.withhold` | `[]` | Key names removed from every tool's output and from confirmation previews, matched exactly, or for a dotted name such as `customer.address` as the `address` inside `customer` (call time); a model column it names is left out of the model source's filters and sorts, and a Filament field out of the fields, filters and sorts its tools name (compile time). The audit is unchanged. See [withholding](/guide/audit-and-events#withholding). |

## integrations

See [documentation packages](/guide/documentation-packages).

| Key | Default | Effect |
| --- | --- | --- |
| `integrations.scramble.enabled` | `true` | Reads Scramble attributes as schema. Compile time. |
| `integrations.scramble.read_headers` | `false` | Turns documented headers into inputs. Compile time. |
| `integrations.scramble.responses` | `false` | Types each route tool's output from the response Scramble infers. Runs the generator once per compile. Compile time. |
| `integrations.scribe.enabled` | `true` | Reads Scribe docblock annotations as schema. Compile time. |

## tokens

Durations are written `30s`, `5m`, `2h` or `90d`. On the command line, `0` or `never` means no expiry.

| Key | Default | Effect |
| --- | --- | --- |
| `tokens.prefix` | `mcpb_` | Prepended to every token and checked by the guard before lookup. Call time. |
| `tokens.default_expiry` | `90d` | Lifetime of a new token when `--expires` is not given. Command (`mcp-bridge:token`). |
| `tokens.max_lifetime` | `null` | The longest a token may live, for example `90d`. Set, every token expires: one asked for with no expiry, or a later one, gets the cap, from the command, both token screens, the token API and `createMcpToken()` alike, and the screens and the API require an expiry within it. `null` sets no cap; a value that is not a duration, such as `3mo`, refuses to issue rather than set none. Issue time. |

## panel

See [the token panel](/guide/panel).

| Key | Default | Effect |
| --- | --- | --- |
| `panel.enabled` | `true` | Serves the panel. `false` answers `404`. Read on each request, so it holds with a cached route table. |
| `panel.path` | `mcp-bridge` | Where the page lives. Boot. |
| `panel.middleware` | `['web', Authorize::class]` | The session stack and the check that opens the panel to the local environment or to users the `viewMcpBridge` gate allows. Add an `auth:<guard>` entry before `Authorize` to take the user from another guard. Boot. |

## api

See [a JSON API for your own screen](/guide/panel#a-json-api-for-your-own-screen).

| Key | Default | Effect |
| --- | --- | --- |
| `api.enabled` (`MCP_BRIDGE_API`) | `false` | Registers the token API's routes; off, they do not exist. Boot: with a cached route table, run `route:cache` after changing it. |
| `api.prefix` (`MCP_BRIDGE_API_PREFIX`) | `mcp-bridge/api` | Where the endpoints live. Boot. |
| `api.middleware` | `['api', 'auth:sanctum']` | The stack and guard the endpoints run under: set the one your front end signs in on. Who may use them is decided by `McpTokenPolicy`, which asks the `viewMcpBridge` rule whatever this holds. Boot. |
| `api.issue` | `true` | Whether people issue their own tokens through the API. `false` answers the issue call `403` and says so in the list's `meta.issue`; listing and revoking tokens and OAuth connections still work. The page and the Filament plugin are not affected. Call time. |

## uploads

See [file uploads](/guide/uploads).

| Key | Default | Effect |
| --- | --- | --- |
| `uploads.enabled` | `true` | Offers the `upload_file` tool where a tool takes a file. Call time. |
| `uploads.disk` | `local` | Disk staged files are written to. Call time. |
| `uploads.max_kb` | `10240` | Largest file `upload_file` takes, in kilobytes. Call time. |
| `uploads.ttl` | `24h` | How long a staged file waits to be used. Call time, and by `mcp-bridge:prune-uploads`. |
| `uploads.link.enabled` (`MCP_BRIDGE_UPLOAD_LINK`) | `false` | Offers the `request_upload` tool where a tool takes a file, and registers the page behind its links; off, neither exists. Boot: with a cached route table, run `route:cache` after changing it. |
| `uploads.link.path` | `mcp-bridge/upload` | Where the page is. Boot. |
| `uploads.link.domain` | `null` | The host the page is on; `null` for the host the agent asked on. Boot. |
| `uploads.link.middleware` | `['web']` | What the page runs through, always without the CSRF check. Boot. |
| `uploads.link.guard` | `null` | The guard on which the person the link was made for must be signed in. `null` lets whoever holds the link send the file. Call time. |
| `uploads.link.ttl` | `30m` | How long a link waits for its file. The file then waits for `uploads.ttl`. Call time. |
| `uploads.link.max_kb` | `204800` | Largest file a link takes, in kilobytes. The tool's own rules and PHP's limits hold as well. Call time. |

## audit

See [audit and events](/guide/audit-and-events).

| Key | Default | Effect |
| --- | --- | --- |
| `audit.driver` | `database` | Where the trail goes: `database`, `log` or `none`. Call time. |
| `audit.retention_days` | `90` | What `mcp-bridge:prune-audit` keeps. Command (`mcp-bridge:prune-audit`). |

## database

| Key | Default | Effect |
| --- | --- | --- |
| `database.connection` | `null` | Connection for the package's tables, where `null` is the default. Read by the migrations and on every query. |
| `database.table_prefix` | `mcp_bridge_` | Prefix for `tokens`, `audit`, `uploads` and `kills`. Read by the migrations and on every query. |
| `database.morph_key_type` | `null` (`MCP_BRIDGE_MORPH_KEY_TYPE`) | The key type of the models that own tokens and uploads: `int`, `uuid` or `ulid`. `null` follows Laravel's default, which `Schema::morphUsingUuids()` and `morphUsingUlids()` change. Read once, by a migration that changes the column only while the table is empty, so set it before the first `migrate`; [getting started](/guide/getting-started) shows how to run it again. |

## routes

Entries keyed by route name, which `McpBridge::routes([...])` in a service provider adds to. This layer needs no change to the code it describes. Compile time, except `withhold` and `withhold_input`, which are also read when a tool is called. See [three places to declare a route](/sources/route#three-places-to-declare-a-route).

| Key | Default | Effect |
| --- | --- | --- |
| `routes` | `[]` | One entry per route, with the keys below. |
| `routes.<name>.tool` | unset | `true` opts the route in, as `#[McpTool]` does. `#[McpIgnore]` still keeps it out. |
| `routes.<name>.confirm` | unset | `true`, or the message to show, asks for confirmation as `#[McpConfirm]` does. Never removes a confirmation the code or `security.destructive` asks for. |
| `routes.<name>.abilities` | `[]` | Gate abilities the caller needs, added to those `#[McpAbility]` declares. |
| `routes.<name>.description`, `routes.<name>.title` | unset | What the agent reads about the tool. Beat `#[McpTool(description:, title:)]` and API documentation. |
| `routes.<name>.name` | unset | Renames the tool, sanitised and module-prefixed like a name from the code. Beats `#[McpTool(name:)]`. |
| `routes.<name>.rate_limit` | unset | Replaces the tool's limit. Beats `#[McpRateLimit]`. |
| `routes.<name>.withhold` | `[]` | Keys removed from this route's answer, added to `sources.route.withhold`. Call time. |
| `routes.<name>.withhold_input` | `[]` | Input fields this route never takes from an agent, added to `sources.route.withhold_input`. Compile time and call time. |
| `routes.<name>.audit_mask` | `[]` | Arguments this route's calls have masked in the audit trail, by exact path (`answers`, `answers.*.note`), added to `#[McpParam(auditMask: true)]`. Output is untouched. See [masking one tool's arguments](/guide/audit-and-events#masking-one-tool-s-arguments). Call time. |
