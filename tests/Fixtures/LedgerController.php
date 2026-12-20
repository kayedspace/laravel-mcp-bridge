<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpTool;

class LedgerController extends LedgerBaseController
{
    use MasksLedgerCustomers;

    #[McpTool(description: 'Post a ledger entry.')]
    #[McpOutput(withhold: ['margin'])]
    public function store(): JsonResponse
    {
        return new JsonResponse(['id' => 1]);
    }

    public function destroy(): JsonResponse
    {
        return new JsonResponse(null, 204);
    }

    public function refund(): JsonResponse
    {
        return new JsonResponse(null, 204);
    }
}
