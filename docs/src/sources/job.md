# Jobs

A queued job becomes a tool for work that happens in the background: send a digest, recalculate a figure, import a file. The agent is told the work was accepted, and can ask later what became of it.

## Declare a job

Put three attributes on the class:

```php
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool(description: 'Recalculate one course.')]
#[McpScope('ops:write')]
#[McpAbility('run-reports')]
class RecalculateCourse implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Course $course,
        public CourseStatus $status = CourseStatus::Draft,
        public ?string $reason = null,
        public bool $force = false,
    ) {}

    public function handle(): void
    {
        // ...
    }
}
```

Then switch the source on, since it is off by default, and run a worker for its queue:

```php
// config/mcp-bridge.php
'sources' => [
    'job' => [
        'enabled' => true,
        'paths' => ['app/Jobs'],   // globs work: 'modules/*/app/Jobs'
        // ...
    ],
],
```

The agent now has `recalculate_course` on the `ops` server. A call answers:

```json
{ "status": "queued", "job": "RecalculateCourse", "queue": "mcp-bridge", "id": "9d3c..." }
```

The attributes are the only way to opt a job in. A package's job cannot carry them: extend it in a class of your own under `paths`.

### Settings, on the class or in configuration

| Setting | On the job | In `sources.job` |
| --- | --- | --- |
| Name, title, description | `#[McpTool(name:, title:, description:)]` | None. Left out, they come from the class name |
| Who may call it | `#[McpScope]`, `#[McpAbility]` | None |
| Queue, connection, delay | `#[McpQueue(queue: 'reports', connection: 'redis', delay: 30)]` | `queue` |
| Run inside the call | `#[McpQueue(sync: true)]` | None |
| Confirmation | `#[McpConfirm('Send it now?')]`, `#[IsDestructive]` | `confirm` in [its entry](/reference/configuration#classes) |
| Rate limit | `#[McpRateLimit(10)]` | `rate_limit`, or in [its entry](/reference/configuration#classes) |
| How long to expect | `#[McpTimeout(120)]` | `timeout` |
| Server | `#[McpGroup('reports')]`, for a server whose `groups` claims it | `server` |
| An input's description, or hiding one | `#[McpParam]` | None |
| Never served | `#[McpIgnore]` | `exclude` in [its entry](/reference/configuration#classes) |

An attribute beats the source's setting. An entry under [`classes`](/reference/configuration#classes) holds one class back without touching its code, and never serves one:

```php
// config/mcp-bridge.php
'classes' => [
    App\Jobs\SendInvoices::class => ['confirm' => 'Send them now?', 'rate_limit' => '2/hour'],
],
```

## Inputs

The constructor is the schema. The job above takes:

- `course`, an integer, required. The job receives the `Course` record. An id nobody has answers a not-found error, and a call without one a validation error.
- `status`, one of the enum's values, `draft` when left out. The job receives the enum case.
- `reason`, a nullable string, and `force`, a boolean.

A date is built from its string. A [`spatie/laravel-data`](https://github.com/spatie/laravel-data) parameter gives its own rules as inputs, flat, and the job receives the object. A service is resolved from the container.

A parameter that JSON cannot fill (untyped, a closure, an interface that is not a model) refuses the job when the manifest compiles, naming the parameter. So does a parameter typed as a user model, until it says whose user it is: `#[McpParam('user', fromAuth: true)]` is the caller, `fromAuth: false` an id the agent sends. [User parameters](/sources/action#user-parameters) has the rule.

## What became of it

Every server that carries a job tool also carries `job_status`. It takes the `id` of a queued job:

```json
{ "id": "9d3c...", "status": "done", "job": "RecalculateCourse", "tool": "recalculate_course", "queued_at": "...", "started_at": "...", "finished_at": "...", "error": null }
```

- **The status** is `queued`, `running`, `done` or `failed`. A job the worker [refused to run](#authority-outlives-dispatch) is `failed`, with the reason.
- **Who may ask:** only the actor who queued the job, on the same server and in the tenant [`ResolvesTenant`](/guide/multi-tenancy#binding-tokens-to-a-tenant) named then. Any other id reads as one that never existed. With an [`execution.middleware`](/guide/multi-tenancy#calls-made-outside-http), which can enter a tenant around the job and not around the question, a question that names no tenant is answered too.
- **What a failure says:** `error` holds the exception's message only while `security.expose_error_details` is on. Otherwise the text points to the application's log.
- **How long it lasts:** `sources.job.status_ttl`, `24h` by default, in the cache.

A job that cannot carry middleware returns no `id`, so there is nothing to ask.

## The queue

Agents' work goes to a queue of its own, `mcp-bridge` by default, so it never holds up your application's.

### Synchronous jobs

`#[McpQueue(sync: true)]` runs the job inside the call and waits, for work short enough to wait for. It answers `{ "status": "completed", "job": "SendDigestNow" }`:

```php
#[McpTool(description: 'Send the digest and wait.')]
#[McpScope('ops:write')]
#[McpAbility('run-reports')]
#[McpQueue(sync: true)]
class SendDigestNow implements ShouldQueue { /* ... */ }
```

A job that does not implement `ShouldQueue` always runs this way.

## Authority outlives dispatch

A job asks again when the worker picks it up, as the person who queued it, so revoking a token stops work already queued. The job fails with `JobNoLongerAuthorized` when:

- its tool, the job source, its server or everything was switched off with the [kill switch](/guide/operations#the-kill-switch). `php artisan queue:retry` runs it once the tool is back on;
- the account is gone, or your [`accessMcp` gate](/guide/security#who-may-use-mcp-at-all) no longer lets it use the server;
- the package, Sanctum or Passport token it was queued with was revoked, deleted or has expired;
- the person no longer holds a scope of the tool, where [`GrantsMcpScopes`](/guide/security#scope-levels) is bound;
- the ability is lost.

Your gate and your `GrantsMcpScopes` are asked in the worker, where there is no HTTP request: answer from the person and the server they are given.

- **A job that cannot carry the check**, because it declares `$middleware` as anything but public, is refused at dispatch with `MCP_BRIDGE_SERVER_ERROR`. Return its middleware from the job's `middleware()` method instead.
- **Not asked again:** a synchronous job, which has already run; a job without `#[McpAbility]`, possible only with `security.require_scope_for_non_http` off; and any job with `sources.job.reauthorize` off.

## Safety

A job is **not** destructive by default, and nothing is read from its name. Mark one that destroys data `#[IsDestructive]`, and it asks for [confirmation](/guide/security#destructive-calls-and-confirmation).

Nothing interrupts a job. `#[McpTimeout]` tells the agent what to expect, and how long a retry with the same [idempotency key](/concepts/output-and-errors#retries-and-idempotency-keys) waits for the first call.

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.job.enabled` | `false` | Switch the source on. |
| `sources.job.server` | `ops` | The server these tools are served from. |
| `sources.job.queue` | `mcp-bridge` | The queue agent work is dispatched to. |
| `sources.job.paths` | `['app/Jobs']` | Where classes are scanned. |
| `sources.job.timeout` | `30` | Seconds a retry waits for a job without `#[McpTimeout]`. Compile time. |
| `sources.job.rate_limit` | none | The limit of a job without `#[McpRateLimit]`, such as `30/minute`. Compile time. |
| `sources.job.reauthorize` | `true` | Ask again, when the job runs, whether its agent may still have it. Call time. |
| `sources.job.status_ttl` | `24h` | How long `job_status` can answer for a queued job. Call time. |
