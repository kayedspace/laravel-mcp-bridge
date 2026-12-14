<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Contracts;

use KayedSpace\McpBridge\Data\AuditEntry;

/**
 * What the application knows about a call that the package does not, added
 * to its audit row: a tenant, the OAuth client that made it, a support
 * ticket. Asked while the request is still running, so the answer can read
 * the request, the guard and the tenant the application resolved.
 *
 * Optional: with nothing bound, rows carry no context.
 */
interface AddsAuditContext
{
    /** @return array<string, mixed> */
    public function for(AuditEntry $entry): array;
}
