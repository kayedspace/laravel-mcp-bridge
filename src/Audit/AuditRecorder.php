<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Audit;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Contracts\StoresAudit;
use KayedSpace\McpBridge\Data\AuditEntry;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Enums\Outcome;
use KayedSpace\McpBridge\Security\CurrentToken;

/**
 * Turns a finished call into an audit entry.
 *
 * One recorder for every source, which is the point: a team asking what an
 * agent did should not have to know whether it did it through a route, a
 * command or a job.
 */
class AuditRecorder
{
    public function __construct(
        protected StoresAudit $store,
        protected Redactor $redactor,
        protected Repository $config,
    ) {}

    public function record(ToolCall $call, ToolResult $result, int $durationMs, Outcome $outcome, ?int $status = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        $this->store->record($this->entry(
            $call->definition->name, $call->definition->source, $call->definition->server, $call->actor, $call->arguments, $call->clientName, $call->requestId, $outcome, $result,
            status: $status,
            durationMs: $durationMs,
            confirmed: $call->confirm !== null,
        ));
    }

    /**
     * A call to a name no tool has. There is no definition, so the name as
     * sent stands in for one, cut to fit, under the source `unknown`.
     *
     * @param  array<string, mixed>  $arguments
     */
    public function recordUnknown(string $name, string $server, Authenticatable $actor, array $arguments, ?string $client, string $requestId, ToolResult $result): void
    {
        if ($this->enabled()) {
            $this->store->record($this->entry(mb_substr($name, 0, 255), 'unknown', $server, $actor, $arguments, $client, $requestId, Outcome::Refused, $result));
        }
    }

    /** @param  array<string, mixed>  $arguments */
    protected function entry(string $tool, string $source, string $server, Authenticatable $actor, array $arguments, ?string $client, string $requestId, Outcome $outcome, ToolResult $result, ?int $status = null, int $durationMs = 0, bool $confirmed = false): AuditEntry
    {
        $id = $actor->getAuthIdentifier();
        $token = CurrentToken::of($actor);

        return new AuditEntry(
            tool: $tool,
            source: $source,
            server: $server,
            actorType: $actor::class,
            actorId: is_scalar($id) ? (string) $id : null,
            client: $client,
            requestId: $requestId,
            arguments: $this->redactor->mask($arguments),
            outcome: $outcome,
            errorCode: $result->errorCode,
            status: $status,
            durationMs: $durationMs,
            confirmed: $confirmed,
            tokenId: $this->tokenKey($token),
            tokenType: $token?->getMorphClass(),
        );
    }

    protected function tokenKey(?Model $token): ?string
    {
        $key = $token?->getKey();

        return is_scalar($key) ? (string) $key : null;
    }

    protected function enabled(): bool
    {
        return $this->config->string('mcp-bridge.audit.driver', 'database') !== 'none';
    }
}
