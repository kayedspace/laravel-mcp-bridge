<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Commands;

use Illuminate\Console\Command;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/** An ability and no scope: half the authority a command must declare. */
#[McpTool(description: 'Print statistics, with an ability and no scope.')]
#[McpAbility('run-reports')]
#[IsReadOnly]
class AbilityOnlyStats extends Command
{
    protected $signature = 'stats:ability-only';

    public function handle(): int
    {
        return self::SUCCESS;
    }
}
