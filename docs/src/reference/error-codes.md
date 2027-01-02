# Error codes

Every refusal and failure carries a stable code, so you can match on it in tests, alerts and the audit trail. The agent itself receives the message text.

Codes appear in `mcp-bridge:call`, `ToolResult::$errorCode` (tests), the audit table's `error_code` column and the `ToolCalled` event.

## Refusals at compile time

These explain why a candidate was found and not exposed. They show in `mcp-bridge:tools --refused`, and `assertToolRefused()` accepts any of them as its `$code`.

| Code | Meaning |
| --- | --- |
| `MCP_BRIDGE_NOT_EXPOSED` | Not opted in. "Add #[McpTool] to opt it in." Deliberate, and only shown by the lint with `--all`. |
| `MCP_BRIDGE_IGNORED` | The candidate carries `#[McpIgnore]`, its entry under `classes` excludes it, or your documentation does. |
| `MCP_BRIDGE_SOURCE_REFUSED` | A source or the authority rule refused it. The message names the cause: a missing scope or ability, a denied command, a command outside the allowed namespaces, a model with no policy or a silent policy, a signature that cannot be built from JSON, or a Filament action whose shape an agent cannot drive, whose form asks for a secret its entry does not accept, or whose Filament lacks a member running it relies on, or a list of related records whose page or relationship does not exist. [The lint](#lint-findings) says whether it is an error, a warning or a note. |
| `MCP_BRIDGE_NAME_TAKEN` | An earlier candidate already holds the tool name this one compiles to. The message names the holder and the fix: give it `#[McpTool(name: ...)]`, or a `name` in its entry, for a Filament action also `#[McpAction(name: ...)]`. The build succeeds and every other tool is served. The lint reports the collision as `MCP_BRIDGE_LINT_COLLISION`. See [collisions](/concepts/naming#collisions). |
| `MCP_BRIDGE_INVALID_DEFAULT_SCOPES` | The tool declares no scope and `security.default_scopes`, which would give it one, is set without a non-empty `read` and `write`. Not served, because served it would ask for no scope at all. The lint reports it as an error. |
| `MCP_BRIDGE_INVALID_RATE_LIMIT` | The rate limit the tool would run with cannot be read, so the tool is not served rather than served with no limit. The message names the value and where it was set: `routes.<name>.rate_limit`, `#[McpRateLimit]`, `sources.<key>.rate_limit`, or its `.read` or `.write` member. Asked only of a candidate nothing else refused. The lint reports it as an error. |

## Refusals at call time

Returned before the source runs.

| Code | Meaning |
| --- | --- |
| `MCP_BRIDGE_UNKNOWN_TOOL` | No tool by that name is available to the caller: it is hidden from them, or does not exist. The two are answered in the same words, directly and through `execute_tools`, and both are audited. |
| `MCP_BRIDGE_DISABLED` | The tool, its source or its server is switched off with `mcp-bridge:kill`. "Do not retry." |
| `MCP_BRIDGE_SCOPE` | The actor's token lacks a required scope ("needs the scope"), the caller is unauthenticated, the actor holds no token ("holds no token"), or the guard cannot report token abilities. See [fails closed](/guide/security#a-guard-that-cannot-report-abilities-fails-closed). |
| `MCP_BRIDGE_ACCESS` | The application's `accessMcp` gate denied this account, so it may use none of this server's tools. "Do not retry." |
| `MCP_BRIDGE_FORBIDDEN` | The Gate denied a declared ability. Also used when a route, action or model policy answers 403. "Do not retry." |
| `MCP_BRIDGE_RATE_LIMITED` | The per-tool limit was hit. Includes the seconds to wait. Also used for a 429 from a route. |
| `MCP_BRIDGE_INVALID_RATE_LIMIT` | The tool's rate limit cannot be read. Only a manifest built before the compiler refused such a tool can carry one; rebuild it. "Do not retry." |
| `MCP_BRIDGE_UNKNOWN_ARGUMENT` | An argument no field of the tool declares. The message names the arguments the tool accepts, so the agent can correct the call. Checked before the gate, so a destructive call with a typo is refused before anyone is asked to confirm it, and only for a caller who can see the tool, so nobody else learns the names. A tool that declares no inputs lets everything through, because a remote tool with a free-form schema looks the same as one with none. |
| `MCP_BRIDGE_UPLOAD_PENDING` | The call names an upload whose file has not arrived yet, so nothing was done. Make the same call again once the file was sent through its [link](/guide/uploads#an-upload-link). Checked before the gate, for a caller who can see the tool. |
| `MCP_BRIDGE_CONFIRMATION_REQUIRED` | Not an error. A destructive tool answered with a preview and a handle. `isError` is `false`. |
| `MCP_BRIDGE_CONFIRMATION_EXPIRED` | The handle was already used, has expired, was forged, or the arguments, tool or actor changed. Call again without it. |

## Refusals after the gate

Returned once the gate has agreed, before the source runs.

| Code | Meaning |
| --- | --- |
| `MCP_BRIDGE_IN_FLIGHT` | A call carrying this `idempotency_key` and these arguments has not answered yet. Within the tool's timeout, wait and retry with the same key. Past it, the message says that the first call may have stopped part way: check whether its work was done, and send a new key if it was not. See [retries and idempotency keys](/concepts/output-and-errors#retries-and-idempotency-keys). |

## Failures while running

Returned after a source ran, mapped by `ErrorMapper`.

| Code | Meaning |
| --- | --- |
| `MCP_BRIDGE_VALIDATION` | Validation failed (422). The message lists `field: message` lines and the structured content carries `errors`. An `upload_id` the caller cannot use is answered with it too, before the source runs. |
| `MCP_BRIDGE_UNAUTHENTICATED` | The route answered 401. |
| `MCP_BRIDGE_UNAVAILABLE` | The route answered 503, which is maintenance mode holding the sub-request as it holds any request. Retry later. |
| `MCP_BRIDGE_NOT_FOUND` | A missing record (404), or a path value that would lead a route tool to a route other than its own. A tool that takes a record's key (a route parameter or a model key) adds a hint to use the matching list tool. |
| `MCP_BRIDGE_BAD_REQUEST` | The route answered 400 and the message is passed through. A rejected filter, sort, include or field, from Spatie or from `ApiQuery`, arrives here, and the message names the allowed values. |
| `MCP_BRIDGE_NON_JSON` | A route or an OpenAPI operation answered with something that is not JSON. |
| `MCP_BRIDGE_SERVER_ERROR` | A 5xx, or an unclassified failure. Never carries internals unless `security.expose_error_details` is on. Also an exception thrown by a call middleware, the source or the shaping (recorded as `failed`, and the idempotency key released), a class in `execution.middleware` that does not exist (named in the message), a source that is not registered, or a job that cannot carry the re-authorisation check. |
| `MCP_BRIDGE_COMMAND_FAILED` | A command could not run, or exited non-zero. Carries the exit code and the output tail. |
| `MCP_BRIDGE_JOB_FAILED` | A job could not be dispatched. |
| `MCP_BRIDGE_CANCELLED` | A model tool's create, update or delete was not done, because an observer or a listener of the model's events returned `false` (409). "Do not retry the same call." |
| `MCP_BRIDGE_FILAMENT_STOPPED` | A Filament action halted or cancelled before it finished (409). Anything it wrote before stopping stays written unless it runs in a database transaction. Carries the notifications it sent. See [Filament actions](/sources/filament-actions). |
| `MCP_BRIDGE_FILAMENT_FAILED` | A Filament action ran and reported failure with `failure()` (409). Carries the notifications it sent. |
| `MCP_BRIDGE_UNCERTAIN` | Not an error: `isError` is `false`. A Filament action or page form ran to its end and sent a danger notification, so part of its work may be saved. The answer says to check the record before trying again. Recorded as `failed`, and the idempotency key keeps this answer. See [what an action answers](/sources/filament-actions#what-it-answers). |
| `MCP_BRIDGE_REMOTE_ERROR` | A remote tool reported an error. Carries the remote's message. |
| `MCP_BRIDGE_REMOTE_UNAVAILABLE` | A remote server or an OpenAPI document's API could not be reached (HTTP 502). |

## Lint findings

`mcp-bridge:lint` reports findings with a level. It exits non-zero only when an error is present.

| Code | Level | Meaning |
| --- | --- | --- |
| `MCP_BRIDGE_SOURCE_REFUSED` | error, warning or note | Something that is meant to be exposed will not be. A Filament resource, list of related records or action listed in `sources.filament` is an error, because listing it is what asked for it. Under `sources.filament.expose = all`, a resource or a list of related records found on the panel that cannot be read is a warning, and so is an action refused for a secret its form asks for, for a field `withhold_input` names that its form requires, or because a closure of its form fails on a blank record. An `exclude` that names an action or a list no page of the resource has is a warning too, since what it was meant for is served. Any other action found there that cannot be served is a note, shown with `--all`. |
| `MCP_BRIDGE_LINT_COLLISION` | error | Two candidates compile to one tool name. |
| `MCP_BRIDGE_LINT_FILAMENT_SCOPE` | error | `sources.filament.expose` is `all` and `sources.filament.scopes.read` or `.write` is not set, so no Filament tool of that kind is served unless its entry names its own scopes. Reported once, naming the key, and once for each panel whose own entry sets `expose = all` and leaves a scope unset, naming that entry. See [serving the whole panel](/sources/filament-panels#serve-the-whole-panel). |
| `MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED` | error | The installed Filament or Livewire lacks a member the Filament source relies on, so no action or list of related records is served, and every other list has no `search`, `sort`, `tab` or `filter`. Reported once, under `sources.filament`, naming the member, the installed versions and what to update. See [Filament versions](/sources/filament#filament-versions). |
| `MCP_BRIDGE_INVALID_RATE_LIMIT` | error | A rate limit that cannot be read, so the tool is not served. |
| `MCP_BRIDGE_INVALID_DEFAULT_SCOPES` | error | `security.default_scopes` cannot be read, so the tools it would scope are not served. |
| `MCP_BRIDGE_LINT_INTERACTIVE` | error | A command calls a prompt, and an agent cannot answer one. |
| `MCP_BRIDGE_LINT_RULES_UNREADABLE` | error, or warning | The rules of a FormRequest or data object threw when read, so the tool has none of the fields they describe. A warning instead when the document `schema.openapi` names described the inputs (see [the OpenAPI fallback](/concepts/schema#the-openapi-fallback)). The message names the class, the exception and its message; the hint points at `schema.context`. See [rules that need request state](/concepts/schema#rules-that-need-request-state). |
| `MCP_BRIDGE_LINT_NO_DESCRIPTION` | warning | A description will be generated. |
| `MCP_BRIDGE_LINT_DIVERGENCE` | warning | A documentation attribute and an MCP attribute describe the same field differently. |
| `MCP_BRIDGE_LINT_TOO_MANY_TOOLS` | error | A server holds more tools than its `max_tools`, or the limit is not a whole number. Every tool is still served. The subject is `servers.<key>.max_tools`. |
| `MCP_BRIDGE_LINT_UNKNOWN_ROUTE` | warning | An entry under `routes`, from the file or `McpBridge::routes()`, names a route discovery never finds, so it changes nothing. The subject is `routes.<name>`. |
| `MCP_BRIDGE_LINT_UNKNOWN_CLASS` | warning | An entry under `classes` changes nothing: no command, job, action or model of that name carries `#[McpTool]`, or the entry has a key other than `exclude`, `confirm` and `rate_limit`. The subject is `classes.<class>`. |
| `MCP_BRIDGE_LINT_EMPTY` | warning | The application exposes no tools. The hint: "Add #[McpTool] to an action. mcp-bridge:tools --refused lists what was found and why it is not exposed." |
| `MCP_BRIDGE_LINT_NO_RULES` | warning | A model `create` or `update` tool with no `#[McpInput]` rules, so the database is its only validator. |
| `MCP_BRIDGE_LINT_HIDDEN_DOC` | note | A documented parameter the agent never sees. |
| `MCP_BRIDGE_LINT_FIELDS_OMITTED` | note | A Filament tool left out a column or entry that is hidden from everyone, whose visibility JavaScript decides or whose value a closure computes, or an aggregate the table adds to its own query; or a list input it does not offer: a `QueryBuilder` filter, a filter whose form has no field an agent can fill, a sort on a withheld, redacted or hidden field, or search across one. The tool works without it. See [the fields come from the resource](/sources/filament#the-fields-come-from-the-resource). |
| `MCP_BRIDGE_LINT_TIMEOUT_ADVISORY` | note | A `#[McpTimeout]` on a source that runs in-process, where it tells the agent what to expect and interrupts nothing. |
| `MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE` | warning | An attribute on a source that does not read it: `#[McpQueue]` off a job, `#[McpInput]` on a job or command, a query attribute on a job, action or command, `#[McpTool(operations:)]` off a model, `#[McpTool(description:)]` on a model, a `#[McpParam]` naming a field the tool does not have, `#[McpAction]` off a Filament resource, or on a Filament resource an attribute none of its settings reads (`#[McpTimeout]`, `#[McpTool]` with arguments, `#[McpOutput]` with more than `withhold`), on one of its pages an attribute beside `#[McpAction]`, or on a relation manager one its [list](/sources/filament-related-records#declare-a-list) does not read. It changes nothing where it sits. |
| `MCP_BRIDGE_NOT_EXPOSED`, `MCP_BRIDGE_IGNORED` | note | Deliberate choices, shown only with `--all`. |

## Exceptions

| Class | When |
| --- | --- |
| `Exceptions\JobNoLongerAuthorized` | Before the worker ran a queued job, its tool was switched off, or its actor was deleted or lost the token, the access, the scope or the ability the call had. The job fails rather than running. |
| `Exceptions\UploadRefused` | A file an agent staged is not valid base64 or is larger than `uploads.max_kb`. Its message is what `upload_file` answers; anything else that fails there is reported to your application's log. |
| `Exceptions\TokenCannotBeBound` | A token was asked for that could never authenticate, so none was issued: with `ResolvesTenant` bound, where there is no tenant to bind it to, or with a binding while nothing is bound. |
| `Exceptions\InvalidQueryInput` | `ApiQuery`, running without Spatie, was given a filter, sort, include or field that is not allowed. |
