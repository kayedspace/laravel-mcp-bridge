<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;

/** A user parameter that does not say whose user it is. */
#[McpTool]
#[McpScope('ops:write')]
#[McpAbility('run-reports')]
class RemindMember implements ShouldQueue
{
    use Dispatchable;

    public function __construct(public TestUser $member) {}

    public function handle(): void
    {
        //
    }
}
