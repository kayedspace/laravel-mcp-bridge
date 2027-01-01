# Audit and events

Every call an agent makes is recorded, whatever became of it. There are two ways to see it: a trail you read afterwards, and an event you react to as it happens.

## What gets recorded

`ToolRunner` records a call once, after it has been authorised, run or refused, so a team asking "what did the agent do" does not need to know whether it went through a route, a command or a job. The entry has three possible outcomes:

| Outcome | Meaning |
| --- | --- |
| `allowed` | The gate passed and the source ran it successfully. |
| `refused` | The gate stopped it: scope, ability, rate limit, kill switch. A confirmation handshake is recorded here too, as the start of a destructive call rather than a non-event, and so is a call an `execution.middleware` class answered before the source ran. |
| `failed` | The gate passed and the call went wrong: the source answered with a failure, an exception was thrown by a middleware, the source or the shaping, or a Filament action ran and sent a danger notification (`MCP_BRIDGE_UNCERTAIN`). |

"This agent tried and was not allowed" is the entry that matters most, which is why refusals are written down. That includes a call to a tool the caller cannot see, directly or through `execute_tools`: it is a `refused` entry with `MCP_BRIDGE_UNKNOWN_TOOL`. For a tool that exists but is hidden from the caller, the entry names the tool and [`ToolCalled`](#the-event) fires as for any refusal. For a name no tool has, the entry holds the name as sent, cut to 255 characters, under the source `unknown`, and the names of its arguments with every value masked, since nothing says which of them is a secret. No event fires, since the event carries a tool definition and there is none.

The trail is an Eloquent model, so the questions an operator asks are queries:

```php
use KayedSpace\McpBridge\Models\McpAuditEntry;

// Who called what today, and how long it took.
McpAuditEntry::query()->whereDate('created_at', today())->get(['tool', 'actor_id', 'outcome', 'duration_ms']);

// Refusals for one token, newest first.
McpAuditEntry::query()
    ->where('token_type', $token->getMorphClass())
    ->where('token_id', $token->getKey())
    ->where('outcome', 'refused')
    ->latest()
    ->get();
```

## The audit trail

`audit.driver` chooses where entries go:

| Driver | Behaviour |
| --- | --- |
| `database` (default) | A row in `mcp_bridge_audit`. |
| `log` | One `info` line per call to your logger: `mcp-bridge allowed: list_courses`, with the entry as context. For applications that already ship logs somewhere they can query. |
| `none` | Nothing is written. |

A database entry has these columns:

| Column | Contents |
| --- | --- |
| `tool`, `source`, `server` | Which tool, from which source, on which server. |
| `actor_type`, `actor_id` | The actor the call ran as. |
| `token_type` | The morph class of the token that made the call, a package token, a Sanctum access token or a Passport access token, so an id is never read against the wrong table. Null for a session user. |
| `token_id` | Which of the actor's tokens made the call: the package token's id, or a Sanctum or Passport access token's when the call came without a package token. Null for a session user. One person's Claude and n8n tokens look alike by actor, and revoking the right one starts here. |
| `client` | The name the client declared in its `clientInfo`, which the stateless protocol carries on every request, or `tests` / `mcp-bridge:call` for those paths. |
| `request_id` | A UUID per call, also sent to routes as `X-Request-Id`. |
| `arguments` | The call's arguments, with secrets masked. |
| `outcome`, `error_code` | The outcome and, if any, the code. |
| `duration_ms` | How long the call took. |
| `confirmed` | Whether a confirmation handle accompanied the call. |
| `status` | The HTTP status the source returned, where it returned one. Null for a refusal, since the gate answered and nothing ran to have a status. |
| `context` | What your [`AddsAuditContext`](#adding-your-own-context) added, such as a tenant or the OAuth client. Null when nothing is bound. |
| `created_at` | When. |

The table is indexed for the questions the trail is for:

| Index | Answers |
| --- | --- |
| `tool`, `created_at` | What did this tool do, recently? |
| `actor_type`, `actor_id` | What did this actor do? |
| `token_type`, `token_id` | What did this token do? |
| `outcome`, `created_at` | How many refusals in the last hour? |
| `created_at` | What happened in this window, and what `mcp-bridge:prune-audit` deletes. |

**Secrets are masked by key.** See [redaction](#redaction).

**A row is written after the response.** The `database` driver defers it with Laravel's `defer()`, so a call never waits for its row; a stdio server, which has no response to wait for, writes it at once. In an HTTP request the `InvokeDeferredCallbacks` middleware runs what was deferred. An application with its own `app/Http/Kernel.php` may lack it, and `mcp-bridge:doctor` fails until [it is added](/guide/getting-started#install).

**A failed audit write does not fail the call.** If the audit table is missing, the failure is logged and swallowed. This is a deliberate choice and the uncomfortable one: the tool call has already happened by the time the audit runs, so refusing now would record nothing and still have done the work, and an agent's call failing because of a reporting problem would turn it into an outage. `mcp-bridge:doctor` checks that the table exists.

Keep the table small:

```bash
php artisan mcp-bridge:prune-audit                    # audit.retention_days, default 90
php artisan mcp-bridge:prune-audit --older-than=30d   # whole days
```

### Adding your own context

The package records what it knows. Your application knows more: which tenant the call was in, which OAuth client made it, which support ticket an operator was working. Bind `AddsAuditContext` and its answer lands in the `context` column, and in the log line with the `log` driver:

```php
use KayedSpace\McpBridge\Contracts\AddsAuditContext;
use KayedSpace\McpBridge\Data\AuditEntry;

class AuditContext implements AddsAuditContext
{
    public function for(AuditEntry $entry): array
    {
        return [
            'tenant' => tenant()?->getKey(),
            // The Passport client the person approved, for OAuth calls.
            'assistant' => request()->user()?->token()?->client?->name,
        ];
    }
}

// AppServiceProvider::register()
$this->app->bind(AddsAuditContext::class, AuditContext::class);
```

It is asked while the request is still running, though the row is written after the response, so it can read the request, the guard and the tenant you resolved. The entry it receives says which tool, server and actor the call was. A hook that throws costs the row its context and is logged; the row is still written and the call is unaffected. Filter by it like any JSON column:

```php
McpAuditEntry::query()->where('context->tenant', $tenant->getKey())->latest()->get();
```

The column has a migration of its own, so an application that [owns its migrations](/guide/getting-started#install) publishes again to get it. Until the column exists every row is still written, without its context, and `mcp-bridge:doctor` reports the missing column while `AddsAuditContext` is bound.

Put the tables on another database with `database.connection`, and rename them with `database.table_prefix` (default `mcp_bridge_`). Both are read by the package's models, so you say it once.

## Redaction

`security.redact` (default `password`, `token`, `secret`, `national_id`) is one list with three effects:

- **In what the agent receives**, a key that contains any entry is removed from the result, at any depth and from its paging, because naming a secret an agent cannot have only invites it to ask another way.
- **In the audit trail**, a key that contains any entry is written as `[redacted]`: the key stays and the value does not, because the fact that one was sent is worth keeping.
- **In the model source's schema**, a column that contains any entry is neither filterable, sortable nor writable, because a filter on a secret is an oracle on its value even when the output never shows it. See [the models page](/sources/model#the-schema-comes-from-the-model).

```php
// config/mcp-bridge.php
'security' => [
    'redact' => ['password', 'token', 'secret', 'national_id', 'iban'],
],
```

Matching is loose and case-insensitive, so `new_password`, `password_hint` and `api_token` are all caught. The first two are read at call time, so a change needs no manifest rebuild, except that a Filament tool sends a field whose entry you take away only after one. The third shapes the compiled schema, so a change to it needs one: see [keeping the manifest current](/guide/operations#keeping-the-manifest-current).

Redaction is by key name only. A secret an agent passes under an innocuous name is written as it came, so do not design a tool that takes a secret as an argument. The [`ToolCalled` event](#the-event) carries the raw arguments and is not redacted.

## Withholding

`security.withhold` (default `[]`) lists key names an agent never receives, matched exactly:

```php
// config/mcp-bridge.php
'security' => [
    'withhold' => ['address', 'date_of_birth'],
],
```

- **In what the agent receives**, from every tool and from a confirmation's preview, a key equal to an entry is removed at any depth and from the paging. A dotted entry removes a key where the answer nests it so: `customer.address` takes the `address` inside `customer`, at any depth, and leaves every other `address`. The items of a list need no mention, so `lines.price` and `lines.*.price` both name each line's price; under a map, `*` stands for any one key. `data.address` names the record's own address alone, since every answer's records are under `data`. A Filament field, which says such a path in one key (`customer.address`), is matched the same way, and `customer` takes it too. A Filament tool does not name such a field to the agent either, in `output.fields` of an export or in its output schema, nor one `redact` matches.
- **In the model source's schema**, a column it names is neither filterable nor sortable, because a filter or a sort on it answers what its value is. It stays writable: writing a value shows the agent nothing.
- **In the audit trail**, nothing changes. The trail records what was sent, and a withheld field is not a secret; list a secret under `redact`. A field of a Filament form is the exception: one named here is a [secret field](/sources/filament-forms#secret-fields) of the form, masked like the rest of them.

Use it instead of `redact` for a field that is not a secret: `redact` matches any key that contains an entry, so redacting `address` also takes `billing_address` and `ip_address`. A Filament resource withholds its own fields under [`sources.filament.resources.<resource>.withhold`](/sources/filament#settings-of-a-resource), which keeps them from being read at all.

Read at call time for output and at compile time for the model schema and for what a Filament tool offers, as `redact` is. A name you add takes effect on the next call; one you take away needs the manifest rebuilt before a Filament tool sends it again.

## Masking one tool's arguments

`redact` reaches every tool on every server, matched loosely, and removes the key from output as well. Some arguments are not secrets but should not sit in a trail that administrators read for months: the free-text notes an assistant sends while drafting a record, say. Name them on the tool, and they are masked in the audit trail only:

::: code-group

```php [On the code]
#[McpParam('answers', auditMask: true)]
public function store(StoreAssessmentRequest $request) { /* ... */ }
```

```php [In configuration]
// config/mcp-bridge.php
'routes' => [
    'api.v1.assessments.store' => ['audit_mask' => ['answers']],
],
```

```php [In a service provider]
McpBridge::routes([
    'api.v1.assessments.store' => ['audit_mask' => ['answers']],
]);
```

:::

- **In the audit trail**, the argument's value is written as `[redacted]`, as `redact` writes a secret's. A list or an object named whole is masked whole.
- **In what the agent receives**, nothing changes: the tool's answer, and every other tool's, still carries the key in full.
- **Paths are exact.** `answers` is the argument `answers`, not `answers_count`. `*` stands for any one key, a list's index or a map's key, so `answers.*.note` masks the note of every answer, keyed by number or by name. A list's items may also be written without it, `answers.note`, as every field path may.
- **The three places add up**, as a route's [other lists](/sources/route#three-places-to-declare-a-route) do, and none takes away what another names. The entry and `McpBridge::routes()` are read when the tool is called, so a path added there holds before the manifest is cached again.
- **Where it works.** The attribute masks any route, command, job, action or model tool it is declared on, and `audit_mask` is a route's entry. A Filament tool has neither: its arguments are recorded as sent, less what `redact` masks and its form's [secret fields](/sources/filament-forms#secret-fields).

A refused call is recorded with the same arguments masked, and an argument the tool has no input for with its name alone, since it can be a secret whose name is misspelt. Like `redact`, masking does not reach the [`ToolCalled` event](#the-event), which carries the raw arguments.

## Log context

For the length of a call, three keys sit on Laravel's log context, so every line the route, command or action writes during it names the call that caused it:

| Key | Value |
| --- | --- |
| `mcp.tool` | The tool's name. |
| `mcp.request_id` | The call's request id, the same one the audit entry and the `X-Request-Id` header carry. |
| `mcp.actor` | The actor's id. |

Context rides on a queued job, so a line the job writes later carries them too. The keys are removed when the call ends, whether it succeeded or not.

## The event

`KayedSpace\McpBridge\Events\ToolCalled` is dispatched once per call to a tool that exists, whether or not the audit is switched on. The audit answers a question afterwards by reading rows. The event answers it as it happens, which is what a metrics counter, an alert on a run of refusals or a per-tenant usage meter needs, and none of those should have to poll a table.

```php
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use KayedSpace\McpBridge\Enums\Outcome;
use KayedSpace\McpBridge\Events\ToolCalled;

Event::listen(function (ToolCalled $event) {
    if ($event->outcome === Outcome::Refused) {
        Log::warning('Refused '.$event->call->definition->name, [
            'actor' => $event->call->actor->getAuthIdentifier(),
            'ms' => $event->durationMs,
        ]);
    }
});
```

| Property | Type |
| --- | --- |
| `call` | `ToolCall`: the `definition`, `arguments`, `actor`, `requestId`, `clientName`, `confirm` handle and `idempotencyKey`. |
| `result` | `ToolResult`: `text`, `structured`, `isError`, `errorCode`, `meta`. |
| `outcome` | `Outcome::Allowed`, `Outcome::Refused` or `Outcome::Failed`. |
| `durationMs` | Integer milliseconds. |

One event carries the outcome instead of three classes: a listener that cares about refusals filters on it in a line, while one that counts every call would otherwise subscribe three times and keep the list up to date when a fourth outcome appears.

The event carries the raw `ToolCall`, so its `arguments` are **not** masked. [Redact](#redaction) before you log or ship them.

## Detecting an agent call in your own code

Application code can tell an agent call from a REST call, and name the actor, through the facade: see [the facade](/reference/php-api#the-facade).
