<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpTool;

#[McpOutput(withhold: ['customer_email'])]
#[McpParam('customer', auditMask: true)]
#[McpAbility('see-customers')]
trait MasksLedgerCustomers
{
    #[McpTool]
    #[McpOutput(withhold: ['card_number'])]
    #[McpIgnore]
    public function refund(): JsonResponse
    {
        return new JsonResponse(null, 204);
    }
}
