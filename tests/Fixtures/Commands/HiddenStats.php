<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Commands;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** Opted in with its own authority, and served though a trait it uses declares McpIgnore. */
#[McpTool(description: 'Print statistics, ignored only by a trait.')]
#[McpScope('ops:read')]
#[McpAbility('run-reports')]
#[IsReadOnly]
class HiddenStats extends GuardedCommand
{
    use HiddenFromAgents;

    protected $signature = 'stats:hidden';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
