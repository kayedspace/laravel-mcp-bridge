<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Middleware;

use Closure;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantResolver;

/** Initialises a tenant for a call no HTTP middleware named one for, and stays in it. */
class EntersTenant
{
    public function handle(ToolCall $call, Closure $next): ToolResult
    {
        TenantResolver::$answer = 'entered';

        return $next($call);
    }
}
