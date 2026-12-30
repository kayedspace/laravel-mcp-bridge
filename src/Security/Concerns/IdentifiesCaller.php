<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Security\Concerns;

use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\ToolCall;

/**
 * Whose call this is, for what is remembered between two calls: an
 * idempotent answer and a confirmation. One name for both, so neither can
 * be handed to someone the other would refuse.
 *
 * An id alone is not a person. Two user models share ids, and so do two
 * tenants with a database each; and one person in two tenants, sending the
 * same call to both, means two pieces of work.
 */
trait IdentifiesCaller
{
    protected function caller(ToolCall $call): string
    {
        $identifier = $call->actor->getAuthIdentifier();
        $tenant = $this->app->bound(ResolvesTenant::class) ? $this->app->make(ResolvesTenant::class)->current() : null;

        return (string) json_encode([
            $call->actor::class,
            is_scalar($identifier) ? (string) $identifier : '',
            $tenant === null ? null : (string) $tenant,
        ]);
    }
}
