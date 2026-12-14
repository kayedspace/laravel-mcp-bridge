<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Audit\Concerns;

use Illuminate\Contracts\Container\Container;
use KayedSpace\McpBridge\Contracts\AddsAuditContext;
use KayedSpace\McpBridge\Data\AuditEntry;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The application's AddsAuditContext, asked in the store because every entry
 * reaches one, whichever tool wrote it. Asked when the entry is recorded,
 * before any deferral, so the request it describes is still there to read.
 *
 * @property Container $container
 * @property LoggerInterface $logger
 */
trait AddsContext
{
    protected function withContext(AuditEntry $entry): AuditEntry
    {
        if (! $this->container->bound(AddsAuditContext::class)) {
            return $entry;
        }

        // A hook that throws loses its context, never the row or the call
        // that has already happened, as a failed write does.
        try {
            return $entry->withContext($this->container->make(AddsAuditContext::class)->for($entry));
        } catch (Throwable $exception) {
            $this->logger->warning('mcp-bridge could not add audit context.', [
                'tool' => $entry->tool,
                'exception' => $exception->getMessage(),
            ]);

            return $entry;
        }
    }
}
