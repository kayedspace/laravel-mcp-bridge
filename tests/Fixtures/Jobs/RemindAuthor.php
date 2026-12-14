<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;

/** The caller twice: once as a declared user model, once as whoever is calling. */
#[McpTool]
#[McpScope('ops:write')]
#[McpAbility('run-reports')]
#[McpParam('author', fromAuth: true)]
class RemindAuthor implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    public function __construct(
        public TestUser $author,
        public Authenticatable $requestedBy,
        public string $message,
    ) {}

    public function handle(): void
    {
        //
    }
}
