# Commands

An Artisan command becomes a tool: recalculate figures, rebuild an index, print a report. It runs as the person behind the agent.

A command has no middleware, guard or policy to inherit. So each one is opted in on its own, in every mode, names a scope and an ability, and asks for confirmation until it says it is harmless.

## Declare a command

Put three attributes on the class:

```php
use Illuminate\Console\Command;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpTool(description: 'Recalculate course statistics for a date range.')]
#[McpScope('ops:write')]
#[McpAbility('run-reports')]
class RecalculateStats extends Command
{
    protected $signature = 'stats:recalculate
        {course : The course to recalculate}
        {--from= : Start date}
        {--until=}
        {--force : Ignore the cached figures}
        {--tag=* : Limit to these tags}';

    public function handle(): int
    {
        // ...
        return self::SUCCESS;
    }
}
```

Then switch the source on, since it is off by default:

```php
// config/mcp-bridge.php
'sources' => [
    'command' => [
        'enabled' => true,
        'namespaces' => ['stats', 'reports'],   // recommended in production
        // ...
    ],
],
```

The agent now has `recalculate_stats` on the `ops` server. `php artisan mcp-bridge:tools --refused` names every command that was found and not served, with the reason: one without a scope or an ability, one on the [deny list](#the-deny-list), one outside `namespaces`.

The attributes are the only way to opt a command in, and they are read from the class itself, never a parent or a trait. A package's command cannot carry them: extend it in a class of your own. A bare Symfony command, which does not extend `Illuminate\Console\Command`, is never a tool.

### Settings, on the class or in configuration

| Setting | On the command | In `sources.command` |
| --- | --- | --- |
| Name, title, description | `#[McpTool(name:, title:, description:)]` | None. Left out, they come from the signature and `$description` |
| Who may call it | `#[McpScope]`, `#[McpAbility]` | None |
| Confirmation | `#[McpConfirm('Recalculate now?')]`, `#[IsReadOnly]`, `#[IsDestructive(false)]` | `destructive_by_default`, or `confirm` in [its entry](/reference/configuration#classes) |
| Rate limit | `#[McpRateLimit(10)]` | `rate_limit`, or in [its entry](/reference/configuration#classes) |
| How long to expect | `#[McpTimeout(120)]` | `timeout` |
| Server | `#[McpGroup('reports')]`, for a server whose `groups` claims it | `server` |
| An input's description, or hiding one | `#[McpParam]` | None |
| Keys left out of the answer | `#[McpOutput(withhold:)]` | None: `security.withhold` is for every tool |
| Never served | `#[McpIgnore]` | `deny`, or `exclude` in [its entry](/reference/configuration#classes) |

An attribute beats the source's setting. An entry under [`classes`](/reference/configuration#classes) holds one class back without touching its code, and never serves one:

```php
// config/mcp-bridge.php
'classes' => [
    App\Console\Commands\RecalculateStats::class => ['confirm' => 'Recalculate now?', 'rate_limit' => '2/hour'],
],
```

## Inputs

The signature is the schema:

| Signature | Input |
| --- | --- |
| `{course}` | A required `course` string. |
| `{course?}` or a default | An optional input. |
| `{--from=}` | An optional `from` value. |
| `{--force}` | A boolean flag. `false` leaves it out entirely. |
| `{--tag=*}` | A list. |
| `: The course to recalculate` | The input's description. |

Global console options (`--verbose`, `--env` and the rest) are left out.

## What a call does

`CommandExecutor` calls the command through the console kernel, as `php artisan` does, with three differences:

- **It runs as the actor.** `auth()->id()` is the person behind the agent, so a policy check inside the command sees the real user.
- **It never asks.** `--no-interaction` is always set, so a command that would prompt fails. `mcp-bridge:lint` reports one that calls a prompt as `MCP_BRIDGE_LINT_INTERACTIVE`: add an option for the answer, or mark the command `#[McpIgnore]`.
- **Its output is captured.** Success returns `{ "output": "..." }`, unless `capture_output` is off.

A non-zero exit code answers `MCP_BRIDGE_COMMAND_FAILED`, with the code and the last `output_tail_lines` lines.

When the client sends a progress token, each printed line is also sent as a `notifications/progress` notification while the command runs. The result, the gate and the audit are the same as without one. `stream_output` turns it off.

## Safety

A command is **destructive by default**, because nothing outside it says what it touches. With `security.destructive` at `confirm`, it asks for [confirmation](/guide/security#destructive-calls-and-confirmation) before it runs. One that only reads says so, and runs unasked:

```php
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[McpTool(description: 'Print the current statistics.')]
#[McpScope('ops:read')]
#[McpAbility('run-reports')]
#[IsReadOnly]
class ReadStats extends Command { protected $signature = 'stats:show'; /* ... */ }
```

Setting `destructive_by_default` to `false` turns the default around for every command.

::: info Timeouts are declared, not enforced
Nothing interrupts a command. `#[McpTimeout]` tells the agent what to expect ("Expect it to take up to 120 seconds"), and how long a retry with the same [idempotency key](/concepts/output-and-errors#retries-and-idempotency-keys) waits for the first call. `sources.command.timeout` sets only that wait, for a command without the attribute. How long calls took is in the audit trail's `duration_ms`.
:::

### The deny list

Some commands are refused even with `#[McpTool]` on them:

- **Always:** `migrate`, `migrate:*`, `db:wipe`, `db:seed`, `down`, `up`, `tinker`, `key:generate`, `config:clear`, `cache:clear`, `optimize:clear`, `env:decrypt`, `env:encrypt`, `storage:link`, `vendor:publish`, `schema:dump`, `queue:flush`, `queue:forget`, `queue:restart` and `mcp-bridge:*`.
- **Yours:** the patterns in `sources.command.deny` (`Str::is` syntax). Emptying it does not lift the ones above.
- **Outside `sources.command.namespaces`:** an allowlist. The shipped `['*']` lets any namespace opt in, and `[]` lets none. Name yours in production.

`sources.command.allow_denied` lifts the list for one command name at a time, and nothing else does.

## Configuration

| Key | Default | Effect |
| --- | --- | --- |
| `sources.command.enabled` | `false` | Switch the source on. |
| `sources.command.server` | `ops` | The server these tools are served from. |
| `sources.command.namespaces` | `['*']` | Allowlist of command namespaces; `*` is any, `[]` is none. |
| `sources.command.deny` | `[]` | Extra deny patterns, on top of the built-in ones. |
| `sources.command.allow_denied` | `[]` | Command names allowed despite the deny list. |
| `sources.command.destructive_by_default` | `true` | Whether commands start destructive. |
| `sources.command.timeout` | `60` | Seconds a retry waits for a command without `#[McpTimeout]`. Compile time. |
| `sources.command.rate_limit` | `5/minute` | The limit per actor and tool of a command without `#[McpRateLimit]`. Compile time. |
| `sources.command.capture_output` | `true` | Return what the command printed. Call time. |
| `sources.command.output_tail_lines` | `20` | Lines of output kept on failure. Call time. |
| `sources.command.stream_output` | `true` | Send each printed line as a progress notification, when the client asked for progress. Call time. |
