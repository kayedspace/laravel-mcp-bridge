<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Http;

use KayedSpace\McpBridge\Attributes\McpConfirm;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpTool;

/** Answers with what it validated: a group and a list, each holding what an agent never sends. */
class HandoverController
{
    /** @return array{data: array<string, mixed>} */
    #[McpTool]
    #[McpConfirm]
    #[McpParam('meta.owner', fromAuth: true)]
    #[McpParam('meta.internal', hidden: true)]
    #[McpParam('lines.*.owner', fromAuth: true)]
    #[McpParam('lines.*.internal', hidden: true)]
    public function __invoke(HandoverRequest $request): array
    {
        return ['data' => $request->validated()];
    }
}
