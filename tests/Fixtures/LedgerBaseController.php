<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpConfirm;
use KayedSpace\McpBridge\Attributes\McpGroup;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpTool;

/** What a parent hides for every ledger controller, and what it does not pass on. */
#[McpOutput(fields: ['id'], withhold: ['cost'])]
#[McpParam('note', description: 'Not inherited.', withhold: true)]
#[McpParam('reason', description: 'Not inherited either.')]
#[McpAbility('manage-ledgers')]
#[McpConfirm('Change the ledger?')]
#[McpGroup('ledgers')]
abstract class LedgerBaseController
{
    /** What it withholds reaches an override; its McpIgnore and opt-in do not. */
    #[McpTool(description: 'Not inherited.')]
    #[McpOutput(withhold: ['refund_reference'])]
    #[McpIgnore]
    public function destroy(): JsonResponse
    {
        return new JsonResponse(null, 204);
    }
}
