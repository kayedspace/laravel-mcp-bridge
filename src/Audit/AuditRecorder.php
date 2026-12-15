<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Audit;

use Illuminate\Config\Repository;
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

        $actor = $call->actor;
        $id = $actor->getAuthIdentifier();

        $this->store->record(new AuditEntry(
            tool: $call->definition->name,
            source: $call->definition->source,
            server: $call->definition->server,
            actorType: $actor::class,
            actorId: is_scalar($id) ? (string) $id : null,
            client: $call->clientName,
            requestId: $call->requestId,
            arguments: $this->redactor->mask($call->arguments),
            outcome: $outcome,
            errorCode: $result->errorCode,
            status: $status,
            durationMs: $durationMs,
            confirmed: $call->confirm !== null,
            tokenId: $this->tokenKey($token = CurrentToken::of($actor)),
            tokenType: $token?->getMorphClass(),
        ));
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
