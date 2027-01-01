<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Security\Concerns\IdentifiesCaller;
use KayedSpace\McpBridge\Support\Duration;
use KayedSpace\McpBridge\Support\Fingerprint;
use Ramsey\Uuid\Uuid;
use Throwable;

/**
 * An agent's own key for a write, so a retry does not do the work twice.
 *
 * A dropped connection is the ordinary case, not the adversarial one. The
 * agent cannot tell a lost response from a call that never arrived, so it
 * retries, and a second enrolment or a second charge is the result. A single
 * use confirmation handle already covers destructive tools; this covers the
 * writes that create something, where the damage is a duplicate rather than
 * a deletion.
 *
 * The first call records the key and then its result. A repeat gets the
 * recorded result rather than a second execution, so the agent sees what it
 * would have seen had the first response arrived.
 */
class IdempotencyKeys
{
    use IdentifiesCaller;

    public const INPUT = 'idempotency_key';

    protected const PREFIX = 'mcp-bridge:idempotent:';

    public function __construct(
        protected Cache $cache,
        protected Repository $config,
        protected Application $app,
    ) {}

    public function enabled(): bool
    {
        return $this->config->boolean('mcp-bridge.execution.idempotency.enabled', true);
    }

    /**
     * Claim the key for this call, or hand back what the first call answered.
     *
     * `add` writes only when the key is absent and reports whether it did, so
     * of two calls racing with one key exactly one proceeds.
     *
     * Called only after the authority gate has agreed, so what is handed back
     * is an answer this caller is still allowed to have. Keying on the actor
     * rather than the token is sound for that reason and only for it: the
     * scopes are re-checked on every call, replays included.
     *
     * The key is made once, before the call, and handed back to record():
     * the application's own middleware may enter a tenant in between, and a
     * key made again afterwards would be another one, leaving this one
     * claimed and the answer where no retry looks.
     *
     * Returns null when the caller should go ahead. Fails open rather than
     * closed, unlike a confirmation handle: a cache that cannot answer means
     * a write runs twice at worst, while refusing would mean an agent cannot
     * write at all, and declining to act is not the safer outcome for an
     * operation whose point is to happen once.
     */
    public function claim(string $key, ToolCall $call): ?ToolResult
    {
        try {
            // Held until the call answers, however long that takes. Nothing
            // interrupts a tool at its timeout, so a claim that lapsed there
            // let a retry of a slow payment make it twice. The timeout is
            // kept in it instead, to tell a retry what to think of a call
            // that should have answered by now. At least a day, whatever
            // `idempotency.ttl` says of an answer: a short one would end the
            // claim of a call that is still at work.
            $timeout = max($call->definition->limits->timeout, 1);
            $claim = ['expected_by' => Date::now()->addSeconds($timeout)->getTimestamp()];

            if ($this->cache->add($key, $claim, max($timeout, $this->ttl(), 86400))) {
                return null;
            }

            $recorded = $this->cache->get($key);
        } catch (Throwable) {
            return null;
        }

        if ($recorded instanceof ToolResult) {
            // Marked, because an agent that retried should be able to tell it
            // was answered from the record rather than served twice, and an
            // audit row for a replay should not read like a second write.
            return new ToolResult(
                text: $recorded->text,
                structured: $recorded->structured,
                isError: $recorded->isError,
                errorCode: $recorded->errorCode,
                meta: [...$recorded->meta, 'replayed' => true],
            );
        }

        $expected = is_array($recorded) ? ($recorded['expected_by'] ?? null) : null;

        // Claimed but not yet finished: the first call is still running, or
        // its process died before it could answer. Only somebody who looks
        // at the work can tell which, so a late one is not run again either:
        // the agent is told to look, and that a new key runs it.
        return ToolResult::error('MCP_BRIDGE_IN_FLIGHT', is_int($expected) && Date::now()->getTimestamp() > $expected
            ? 'A call with this idempotency key started and has not answered in the time this tool should take. '
                .'It may still be running, or have stopped part way. Check whether its work was done; if it was not, call again with a new key.'
            : 'A call with this idempotency key is already running. Wait for it, then send the same call again for its answer.');
    }

    /**
     * Whether a call with this key was made already, so nothing it needs is
     * asked for again: a file it used may be gone by the time it is retried.
     */
    public function knows(ToolCall $call): bool
    {
        try {
            return ($key = $this->key($call)) !== null && $this->cache->has($key);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Record what the call answered, so a retry can be given the same thing.
     *
     * Only a success is kept. A failure is not an answer worth repeating: an
     * agent that corrects a validation error and retries with the same key
     * must get the corrected call run, not the old refusal replayed, so the
     * claim is released instead.
     */
    public function record(string $key, ToolResult $result): void
    {
        try {
            $result->isError
                ? $this->cache->forget($key)
                : $this->cache->put($key, $result, $this->ttl());
        } catch (Throwable) {
            // The work is done; failing to remember it is not worth failing
            // the call the agent is waiting on.
        }
    }

    /**
     * The value for a route's own idempotency header: made from what this
     * call's key is made from, so a retry with the agent's key sends the
     * same one, and the call's request id when the agent sent no key, so
     * every such call is new to the route.
     */
    public function header(ToolCall $call): string
    {
        $key = $this->key($call);

        return $key === null ? $call->requestId : Uuid::uuid5(Uuid::NAMESPACE_URL, $key)->toString();
    }

    /**
     * The key this call holds, or null when it holds none.
     *
     * Keys are per tool, per caller and per set of arguments, so one agent's
     * key cannot collide with another's, the same key on a different tool is
     * a different operation, and a key reused with different arguments is a
     * different call rather than a replay of the first. The confirmation
     * handle fingerprints its arguments the same way, for the same reason.
     *
     * None for a read, which is offered no key and may be sent one. Running
     * it twice does no harm, and its answer kept would outlive what it is
     * about: the record's policy is asked by the tool's own code, which a
     * replay never reaches.
     */
    public function key(ToolCall $call): ?string
    {
        $supplied = $call->idempotencyKey;

        if (! $this->enabled() || $supplied === null || $supplied === '' || $call->definition->safety->readOnly) {
            return null;
        }

        return self::PREFIX.hash('sha256', implode('|', [
            $call->definition->name,
            $this->caller($call),
            $supplied,
            $this->fingerprint($call),
        ]));
    }

    protected function fingerprint(ToolCall $call): string
    {
        // The arguments the executor will see, so a retry that adds or drops
        // a hidden field the executor discards anyway is still the same call.
        return Fingerprint::of($call->visibleArguments());
    }

    protected function ttl(): int
    {
        return Duration::seconds($this->config->get('mcp-bridge.execution.idempotency.ttl'), 86400);
    }
}
