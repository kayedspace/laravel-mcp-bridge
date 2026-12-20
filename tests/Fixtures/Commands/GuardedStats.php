<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Commands;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[McpTool(description: 'Print statistics, guarded by itself and its parent.')]
#[McpScope('ops:read')]
#[McpAbility('run-reports')]
#[IsReadOnly]
class GuardedStats extends GuardedCommand
{
    protected $signature = 'stats:guarded';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
