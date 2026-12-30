<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Uploads;

use Illuminate\Support\Str;
use KayedSpace\McpBridge\Audit\Redactor;
use KayedSpace\McpBridge\Contracts\StoresAudit;
use KayedSpace\McpBridge\Data\AuditEntry;
use KayedSpace\McpBridge\Enums\Outcome;

/**
 * A staged file, a link made for one and a file that arrived through it are
 * things an agent did, so they belong in the same trail as everything else it
 * did. The tools behind them are added to the server rather than compiled
 * into the manifest, so they have no definition to run through the normal
 * path and write their own entries.
 *
 * Never the file, which would make the trail a second place to store it, and
 * never a link's address, which anyone who reads it could send a file to.
 *
 * No `ToolCalled`, deliberately. That event carries the `ToolCall` that
 * produced it, and an upload has no definition, no scopes and no limits:
 * handing a listener an invented one would be worse than the gap. A listener
 * that needs uploads specifically can decorate `UploadStore`.
 */
class UploadTrail
{
    public function __construct(
        protected StoresAudit $audit,
        protected Redactor $redactor,
    ) {}

    /** @param array<string, mixed> $arguments */
    public function record(string $tool, string $server, ?string $actorType, mixed $actorId, array $arguments, ?string $client = null): void
    {
        $this->audit->record(new AuditEntry(
            tool: $tool,
            source: 'upload',
            server: $server,
            actorType: $actorType,
            actorId: is_scalar($actorId) ? (string) $actorId : null,
            client: $client,
            requestId: (string) Str::uuid(),
            arguments: $this->redactor->mask($arguments),
            outcome: Outcome::Allowed,
        ));
    }
}
