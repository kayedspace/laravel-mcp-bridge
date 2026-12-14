<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Audit;

use Illuminate\Contracts\Container\Container;
use KayedSpace\McpBridge\Audit\Concerns\AddsContext;
use KayedSpace\McpBridge\Contracts\StoresAudit;
use KayedSpace\McpBridge\Data\AuditEntry;
use Psr\Log\LoggerInterface;

/**
 * The audit trail as log lines, for an application that already ships its logs
 * somewhere it can query them.
 */
class LogAuditLogger implements StoresAudit
{
    use AddsContext;

    public function __construct(protected LoggerInterface $logger, protected Container $container) {}

    public function record(AuditEntry $entry): void
    {
        $entry = $this->withContext($entry);

        $this->logger->info("mcp-bridge {$entry->outcome->value}: {$entry->tool}", $entry->toArray());
    }
}
