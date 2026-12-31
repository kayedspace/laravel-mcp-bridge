<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Audit\AuditRecorder;
use KayedSpace\McpBridge\Audit\Redactor;
use KayedSpace\McpBridge\Contracts\AuthorizesTools;
use KayedSpace\McpBridge\Contracts\PreviewsCalls;
use KayedSpace\McpBridge\Contracts\Source;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Enums\Outcome;
use KayedSpace\McpBridge\Events\ToolCalled;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpUpload;
use KayedSpace\McpBridge\Output\ErrorMapper;
use KayedSpace\McpBridge\Output\OutputShaper;
use KayedSpace\McpBridge\Sources\SourceRegistry;
use KayedSpace\McpBridge\Uploads\Uploads;
use KayedSpace\McpBridge\Uploads\UploadStore;
use Throwable;

/**
 * What happens between an agent asking and an agent being answered:
 * authorize, run, shape, record.
 *
 * One object because there is more than one way in. A connected client
 * arrives through laravel/mcp, a developer arrives through
 * `mcp-bridge:call`, and an application's own test suite arrives through the
 * testing helpers. If each spelled this sequence out, the two that are not
 * the real path would drift from it, and the test that proved a tool was
 * refused would be proving something else.
 */
class ToolRunner
{
    /** The keys every log line written during a call carries. */
    public const CONTEXT = ['mcp.tool', 'mcp.request_id', 'mcp.actor'];

    public function __construct(
        protected SourceRegistry $sources,
        protected AuthorizesTools $gate,
        protected OutputShaper $shaper,
        protected ErrorMapper $errors,
        protected AuditRecorder $audit,
        protected Dispatcher $events,
        protected IdempotencyKeys $idempotency,
        protected Container $container,
        protected Context $context,
        protected Repository $config,
        protected ExceptionHandler $exceptions,
        protected Redactor $redactor,
        protected UploadStore $uploads,
    ) {}

    public function run(ToolCall $call): ToolResult
    {
        $definition = $call->definition;
        $source = $this->sources->get($definition->source);

        if ($source === null) {
            return ToolResult::error(
                'MCP_BRIDGE_SERVER_ERROR',
                "The [{$definition->source}] source is not registered. Rebuild the manifest.",
            );
        }

        $started = hrtime(true);

        // Before the gate, so a destructive call with a typo is refused
        // outright instead of being previewed, confirmed by the user and then
        // refused after the handle was spent. Only for a caller the gate
        // would list the tool for, so nobody else learns a field name. A
        // file that is not there is found here for the same reason.
        $mistaken = $this->gate->visible($definition, $call->actor)
            ? $this->unknownArguments($call) ?? ($this->idempotency->knows($call) ? null : $this->missingFiles($call))
            : null;

        if ($mistaken !== null) {
            $this->record($call, $mistaken, $this->elapsed($started), Outcome::Refused);

            return $mistaken;
        }

        $refused = $this->gate->check($call);

        if ($refused?->errorCode === 'MCP_BRIDGE_CONFIRMATION_REQUIRED' && $source instanceof PreviewsCalls) {
            $refused = $this->previewed($source, $call, $refused);
        }

        if ($refused?->errorCode === 'MCP_BRIDGE_CONFIRMATION_REQUIRED') {
            $refused = $this->withFiles($call, $refused);
        }

        if ($refused !== null) {
            // Recorded too: "this agent tried and was not allowed" is the
            // entry that matters most, and a confirmation handshake is the
            // start of a destructive call rather than a non-event.
            // No status: the gate answered, so nothing was executed to have one.
            $this->record($call, $refused, $this->elapsed($started), Outcome::Refused);

            return $refused;
        }

        // After the gate, never before it. A replay is an answer this caller
        // is still allowed to have, so a token that has lost the scope is
        // refused above rather than handed what the token that held it was
        // given. A refusal therefore never claims the key either, which is
        // what makes a destructive tool callable with one: the first call is
        // answered with a confirmation handle, and the second gets to run.
        //
        // The cost is that a retry spends a rate-limit slot. That is the
        // cheaper of the two mistakes by a wide margin.
        // A call that only asks a field's choices runs nothing, so it never
        // spends or answers from a key meant for the call that does.
        $key = $call->asksOptions() ? null : $this->idempotency->key($call);
        $replayed = $key === null ? null : $this->idempotency->claim($key, $call);

        if ($replayed !== null) {
            // An error here is the claim of a call that has not answered: this one was turned away.
            $this->record($call, $replayed, $this->elapsed($started), $replayed->isError ? Outcome::Refused : Outcome::Allowed);

            return $replayed;
        }

        $status = null;
        $shaped = $this->execute($source, $call, $status);

        // Refused when a middleware answered before the source ran, failed
        // when the source answered badly or could not say its work was done,
        // allowed otherwise. The agent is not answered an error for the last,
        // but an operator looking for what went wrong has to find it.
        $outcome = match (true) {
            $shaped->errorCode === 'MCP_BRIDGE_UNCERTAIN' => Outcome::Failed,
            ! $shaped->isError => Outcome::Allowed,
            $status === null => Outcome::Refused,
            default => Outcome::Failed,
        };

        $this->record($call, $shaped, $this->elapsed($started), $outcome, $status);

        if ($key !== null) {
            $this->idempotency->record($key, $shaped);
        }

        return $shaped;
    }

    /**
     * The confirmation, saying what the call would act on when the source
     * can tell. A preview the caller is refused, or a record it cannot see,
     * is answered instead of the handle, so nobody is asked to agree to a
     * call that would fail on the record it names. What the preview shows
     * is shaped like any answer: a redacted or withheld key never reaches
     * the person through it. What it says to keep out of the trail is kept
     * out of the entry of the confirmation as well.
     */
    protected function previewed(PreviewsCalls $source, ToolCall $call, ToolResult $confirmation): ToolResult
    {
        try {
            $preview = $source->preview($call);
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return $confirmation;
        }

        if (! $preview->successful()) {
            if ($preview->status >= 500 && $preview->exception !== null) {
                $this->exceptions->report($preview->exception);
            }

            return $this->errors->map($preview, $call->definition);
        }

        $meta = [...$confirmation->meta, ...array_intersect_key($preview->meta, ['audit_mask' => true])];
        $payload = is_array($preview->payload) ? $preview->payload : [];
        $subject = is_array($payload['subject'] ?? null) ? $this->redactor->remove($payload['subject']) : [];
        $says = array_filter(
            ['heading' => $payload['heading'] ?? null, 'description' => $payload['description'] ?? null],
            fn (mixed $line): bool => is_string($line) && $line !== '',
        );

        $zones = is_array($payload['time_zones'] ?? null) ? $payload['time_zones'] : [];

        $structured = $confirmation->structured ?? [];
        $structured['confirmation'] = [
            ...(is_array($structured['confirmation'] ?? null) ? $structured['confirmation'] : []),
            ...$says,
            ...($subject === [] ? [] : ['subject' => $subject]),
            ...($zones === [] ? [] : ['time_zones' => $zones]),
        ];

        return new ToolResult(
            text: ($says === [] ? '' : 'The application states: "'.implode('", "', $says).'". ')
                .($subject === [] ? '' : 'It acts on '.json_encode($subject, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'. ')
                .($zones === [] ? '' : 'It reads each time in the zone named here: '.json_encode($zones, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'. ')
                .$confirmation->text,
            structured: $structured,
            isError: $confirmation->isError,
            errorCode: $confirmation->errorCode,
            meta: $meta,
        );
    }

    /**
     * An argument no field declares is refused rather than dropped, because
     * an agent that "filtered" and was handed an unfiltered page acts on the
     * wrong data without knowing it. The root schema stays open for tools
     * whose inputs are intentionally free-form.
     *
     * A tool that declares nothing is left alone: a remote tool with a
     * free-form schema reads the same as one with no inputs, and only the
     * first would be harmed.
     *
     * What was sent under such a name stays out of the trail: a secret whose
     * name is misspelt is still one, and no setting knows the name.
     */
    protected function unknownArguments(ToolCall $call): ?ToolResult
    {
        $fields = $call->definition->input->fields;

        if ($fields === []) {
            return null;
        }

        $declared = [];
        $visible = [];

        foreach ($fields as $field) {
            $name = explode('.', $field->path, 2)[0];
            $declared[$name] = true;

            if (! $field->hidden) {
                $visible[$name] = true;
            }
        }

        $unknown = array_keys(array_diff_key($call->arguments, $declared));

        if ($unknown === []) {
            return null;
        }

        return new ToolResult(
            text: sprintf(
                'Unknown argument [%s]. [%s] accepts: %s.',
                implode(', ', array_map('strval', $unknown)),
                $call->definition->name,
                $visible === [] ? 'no arguments' : implode(', ', array_keys($visible)),
            ),
            isError: true,
            errorCode: 'MCP_BRIDGE_UNKNOWN_ARGUMENT',
            meta: ['audit_mask' => array_map('strval', $unknown)],
        );
    }

    /**
     * An upload the call names that it cannot use: one that is not there
     * for this caller, or a link its file has not arrived through. A call
     * that only asks a field's choices uses none.
     */
    protected function missingFiles(ToolCall $call): ?ToolResult
    {
        if ($call->asksOptions()) {
            return null;
        }

        try {
            $uploads = $this->uploads->sent($call);
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return $this->errors->map(SourceResult::failed(500, null, $exception), $call->definition);
        }

        $unknown = array_filter($uploads, is_null(...));

        if ($unknown !== []) {
            return $this->errors->map(SourceResult::failed(422, [
                'message' => 'The input was not valid.',
                'errors' => array_map(fn (): array => [Uploads::UNKNOWN], $unknown),
            ]), $call->definition);
        }

        $awaited = array_filter($uploads, fn (?McpUpload $upload): bool => $upload?->isAwaited() === true);

        return $awaited === [] ? null : ToolResult::error('MCP_BRIDGE_UPLOAD_PENDING', sprintf(
            'No file has arrived yet for [%s], so nothing was done. Once it was sent through its upload link, make the same call again.',
            implode(', ', array_keys($awaited)),
        ));
    }

    /**
     * The confirmation, naming each file by its name and size: an upload id
     * tells the person who agrees nothing.
     */
    protected function withFiles(ToolCall $call, ToolResult $confirmation): ToolResult
    {
        $files = [];

        foreach ($this->uploads->sent($call) as $input => $upload) {
            $files[] = ['input' => $input, 'name' => $upload?->name, 'size' => $upload?->size];
        }

        if ($files === []) {
            return $confirmation;
        }

        $structured = $confirmation->structured ?? [];
        $structured['confirmation'] = [...(is_array($structured['confirmation'] ?? null) ? $structured['confirmation'] : []), 'files' => $files];

        return new ToolResult(
            text: 'It sends these files, each size in bytes: '.json_encode($files, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).'. '.$confirmation->text,
            structured: $structured,
            isError: $confirmation->isError,
            errorCode: $confirmation->errorCode,
            meta: $confirmation->meta,
        );
    }

    /**
     * The call through the application's own middleware and then the
     * source, with the log context set for the whole of it.
     *
     * The middleware is the one seam between "may this run" and "run it":
     * where a tenant is initialised for a source that runs no HTTP
     * middleware, a tracing span is opened, or a call is metered. A
     * middleware answers with a result of its own to stop the call, the way
     * route middleware returns a response.
     *
     * The context is what makes a log line a route, a command or a job
     * writes during the call name the tool and the request id that caused
     * it, and because context rides on a queued job, a line the job writes
     * later does too.
     */
    protected function execute(Source $source, ToolCall $call, ?int &$status): ToolResult
    {
        // A middleware that does not exist is a tenant never initialised or
        // a meter never run, silently. Every call stops instead, naming it.
        $missing = $this->missingMiddleware();

        if ($missing !== null) {
            $status = 500;

            return ToolResult::error(
                'MCP_BRIDGE_SERVER_ERROR',
                "The call middleware [{$missing}] does not exist. Fix execution.middleware.",
            );
        }

        $this->context->add([
            'mcp.tool' => $call->definition->name,
            'mcp.request_id' => $call->requestId,
            'mcp.actor' => $this->actorId($call),
        ]);

        try {
            $result = (new Pipeline($this->container))
                ->send($call)
                ->through($this->middleware())
                ->then(function (ToolCall $call) use ($source, &$status): ToolResult {
                    $result = $source->execute($call);
                    $status = $result->status;

                    // A source answers a failure it caught rather than
                    // throwing it, so it is reported here, as one thrown is.
                    if ($result->status >= 500 && $result->exception !== null) {
                        $this->exceptions->report($result->exception);
                    }

                    return $result->successful()
                        ? $this->shaper->shape($result, $call->definition)
                        : $this->errors->map($result, $call->definition);
                });
        } catch (Throwable $exception) {
            // The executors catch their own; this is a middleware, the shaper
            // or the mapper. Reported like any application error, answered
            // with the detail the configuration allows, recorded as a
            // failure, and the idempotency key released by the caller so a
            // retry runs rather than being told the call is still in flight.
            $this->exceptions->report($exception);
            $status = 500;

            return $this->errors->map(SourceResult::failed(500, null, $exception), $call->definition);
        } finally {
            $this->context->forget(self::CONTEXT);
        }

        return $result instanceof ToolResult
            ? $result
            : ToolResult::error('MCP_BRIDGE_SERVER_ERROR', 'A middleware answered with something that is not a tool result.');
    }

    /** @return list<class-string> */
    protected function middleware(): array
    {
        $middleware = [];

        foreach ($this->config->array('mcp-bridge.execution.middleware', []) as $class) {
            if (is_string($class) && class_exists($class)) {
                $middleware[] = $class;
            }
        }

        return $middleware;
    }

    /** The first configured middleware that is not a class, or null. */
    protected function missingMiddleware(): ?string
    {
        foreach ($this->config->array('mcp-bridge.execution.middleware', []) as $class) {
            if (! is_string($class) || ! class_exists($class)) {
                return is_scalar($class) ? (string) $class : gettype($class);
            }
        }

        return null;
    }

    /**
     * A call to a name this caller cannot see: hidden from them, or not
     * there at all. Both get the same words, so the answer never says which
     * names are worth asking for, and both reach the trail, since a token
     * trying names is what an operator wants to see. A hidden tool's call
     * goes through the one record path, event included. A name the manifest
     * lacks has no definition for the event to carry, so it is audited only.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function refuseUnknown(string $name, string $server, ?Authenticatable $actor, array $arguments, ?string $client): ToolResult
    {
        $result = ToolResult::error(
            'MCP_BRIDGE_UNKNOWN_TOOL',
            "No tool named [{$name}] is available to you. List the tools to see what you can call.",
        );

        if ($actor === null) {
            return $result;
        }

        $definition = $this->container->make(ManifestRepository::class)->find($name);
        $requestId = (string) Str::uuid();

        if ($definition === null) {
            $this->audit->recordUnknown($name, $server, $actor, $arguments, $client, $requestId, $result);
        } else {
            $this->record(new ToolCall($definition, $arguments, $actor, $requestId, $client), $result, 0, Outcome::Refused);
        }

        return $result;
    }

    protected function actorId(ToolCall $call): ?string
    {
        $identifier = $call->actor->getAuthIdentifier();

        return is_scalar($identifier) ? (string) $identifier : null;
    }

    /**
     * The trail and the event are one step, so an outcome cannot reach the
     * audit without reaching a listener, or the other way round.
     */
    protected function record(ToolCall $call, ToolResult $result, int $durationMs, Outcome $outcome, ?int $status = null): void
    {
        $this->audit->record($call, $result, $durationMs, $outcome, $status);

        $this->events->dispatch(new ToolCalled($call, $result, $outcome, $durationMs));
    }

    protected function elapsed(float|int $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }
}
