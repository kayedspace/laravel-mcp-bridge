<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Commands;

use KayedSpace\McpBridge\Attributes\McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Opted in, with its scope and ability only on its parent: still refused. */
#[McpTool(description: 'Print statistics, guarded only by its parent.')]
#[IsReadOnly]
class InheritedAuthorityStats extends GuardedCommand
{
    protected $signature = 'stats:inherited';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
