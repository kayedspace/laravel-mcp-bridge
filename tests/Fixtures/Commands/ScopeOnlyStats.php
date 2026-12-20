<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Commands;

use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Opted in with its own scope, and an ability only on its parent: still refused. */
#[McpTool(description: 'Print statistics, with its own scope and its parent\'s ability.')]
#[McpScope('ops:read')]
#[IsReadOnly]
class ScopeOnlyStats extends GuardedCommand
{
    protected $signature = 'stats:scope-only';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
