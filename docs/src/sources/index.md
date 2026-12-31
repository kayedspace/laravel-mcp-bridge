# Sources

A [source](/concepts/how-it-works#glossary) finds things your application already declares and turns them into tools, or for `resource` into MCP resources. There are nine. Each is switched on under `sources.<key>` in `config/mcp-bridge.php`.

| Source | Finds | Enabled by default | Opt-in | Authority | Default server |
| --- | --- | --- | --- | --- | --- |
| [`route`](/sources/route) | HTTP routes bound to controller actions | Yes | By `mode` | Inherited from the route | `default` |
| [`command`](/sources/command) | Artisan commands | No | `#[McpTool]`, every mode | `#[McpScope]` and `#[McpAbility]` | `ops` |
| [`job`](/sources/job) | Queueable job classes | No | `#[McpTool]`, every mode | `#[McpScope]` and `#[McpAbility]` | `ops` |
| [`action`](/sources/action) | Action classes | No | `#[McpTool]`, every mode | `#[McpScope]` and `#[McpAbility]` | `ops` |
| [`model`](/sources/model) | Eloquent models, per operation | No | `#[McpTool]`, every mode, plus a policy | `#[McpScope]` and `#[McpAbility]` | `ops` |
| [`filament`](/sources/filament) | Filament resources, as a list and a get tool each, and what you list of theirs: a relation manager's records, as a read tool each, and actions, as a change tool each | No | Configuration or attributes on the resource or relation manager class, per resource, per list of related records and per action | `scopes` and `abilities` in config or as attributes, then the resource's own query and policy, and an action's own `authorize()` | `ops` |
| [`resource`](/sources/resource) | Read-only facts about the application | Yes | `sources.resource.expose` | `sources.resource.scopes`, behind the server's middleware | Servers listing `resource` (`default`); the `records` template on servers with a model `get` tool (`ops`) |
| [`remote`](/sources/remote) | Tools from another MCP server | No | Configuration | `scopes` and `abilities` in config | `ops` |
| [`openapi`](/sources/openapi) | Operations of an OpenAPI document, for an API this application calls | No | Configuration | `scopes` and `abilities` in config | `ops` |

Only HTTP routes follow the `mode` setting. Every other source is opt-in per item in every mode, because it has no middleware or policy to inherit; the Filament source's `expose = all` is the one source-level opt-in, and each tool it serves still needs a scope and an ability answered by a policy method or the resource's own check. It can serve [several panels](/sources/filament#several-panels), each with its own settings; every tool is listed and called behind its panel's access checks. The reasoning is on the [security page](/guide/security).

The table is in compile order, and third-party sources follow it by key. When two candidates want one tool name, the earlier source keeps it and the later candidate is refused, never the build: see [collisions](/concepts/naming#collisions). Model tools carry a `model_` prefix (`model_get_course`) and Filament tools a `filament_` prefix, so that they do not want the names of the routes in front of the same model: see [source prefixes](/concepts/naming#source-prefixes).

## Which server a tool lands on

Route tools land on `default` (`/mcp`, behind `auth:mcp-bridge`) and every other source's tools on `ops` (`/mcp/ops`, behind `auth:mcp-bridge`). The full resolution order, including groups and per-module servers, is in [where a tool lands](/guide/servers-and-modules#where-a-tool-lands).

## Built-in tools

A few tools come from no source. The server adds them itself when they are needed, outside the compiled manifest. `upload_file`, `request_upload` and `job_status` are listed and answered only while the [kill switch](/guide/operations#the-kill-switch) and the [`accessMcp` gate](/guide/security#who-may-use-mcp-at-all) allow it, as every other tool is.

| Tool | Appears on | What it does |
| --- | --- | --- |
| `upload_file` | A server with at least one tool that takes a file, while `uploads.enabled` is on | Stages a file sent as base64 and returns an id to pass as that tool's file input. See [file uploads](/guide/uploads). |
| `request_upload` | A server with at least one tool that takes a file, while `uploads.link.enabled` is on | Makes a one-use link the user opens to send the file, and returns the same kind of id. See [an upload link](/guide/uploads#an-upload-link). |
| `job_status` | A server with at least one job tool | Answers what became of a job a tool queued: `queued`, `running`, `done` or `failed`. See [what became of it](/sources/job#what-became-of-it). |
| `search_tools`, `execute_tools` | A server holding more than `tool_search_threshold` tools (default `40`) | `laravel/mcp`'s `ToolSearch` pair. They replace the flat list: the agent searches the catalogue, then runs what it found. See [tool search](/guide/servers-and-modules#tool-search). |

## Which attributes apply where

Most [attributes](/reference/attributes) work on every source, because authority, safety, limits, output shaping and deprecation are read from the declaration by the compiler. A few are source-specific.

| Attribute | Routes | Commands | Jobs | Actions | Models | Filament resources |
| --- | --- | --- | --- | --- | --- | --- |
| `#[McpTool]` name, title, description | Yes | Yes | Yes | Yes | Opt-in only; the name and description are generated | Opt-in only, on a resource of `sources.filament.panel` or one of its relation managers |
| `#[McpScope]`, `#[McpAbility]` | Optional | Required | Required | Required | Required | Required, unless `expose = all` supplies them |
| `#[McpConfirm]`, `#[McpRateLimit]`, `#[McpGroup]`, `#[McpIgnore]` | Yes | Yes | Yes | Yes | Yes | Yes |
| `#[McpTimeout]`, `#[McpDeprecated]`, `#[McpExample]` | Yes | Yes | Yes | Yes | Yes | No |
| `#[McpOutput]` | Yes | Yes | Yes | Yes | Yes | `withhold` only |
| `#[McpParam]` | Yes, and it can add a field | Yes | Yes | Yes | Yes | `withhold` only, for every action of the resource |
| `#[McpAction]` | No | No | No | No | No | Yes: one action entry each |
| `#[McpInput]` | Yes | No | No | Yes | Yes, for create and update | No |
| `#[McpQueue]` | No | No | Yes | No | No | No |
| Query attributes (`#[QueryModel]`, `#[AllowFilter]`, ...) and `#[Paginate]` | Yes | No | No | No | No | No |

Remote and OpenAPI tools carry no attributes: everything they declare is in their configuration block. A Filament resource's attributes are the forms of its configuration entries, listed under [declaring on the resource](/sources/filament#declaring-on-the-resource), and a relation manager takes those of [its own list](/sources/filament#on-the-class-that-shows-them). `mcp-bridge:lint` reports an attribute that nothing reads on a given source as `MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE`, so check this table when an attribute seems to do nothing.

## Adding your own

The source contract is the package's main extension point. A new source implements `KayedSpace\McpBridge\Contracts\Source` (`key()`, `discover()`, `schema()`, `validate()`, `execute()`) and is registered on the `SourceRegistry`. It never decides whether a call is allowed, never writes audit entries and never shapes its own output. See the [PHP API reference](/reference/php-api#sources).
