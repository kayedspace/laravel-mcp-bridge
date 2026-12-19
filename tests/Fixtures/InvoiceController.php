<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpTool;

class InvoiceController
{
    #[McpTool(description: 'List invoices.')]
    #[McpOutput(withhold: ['margin'])]
    public function index(): JsonResponse
    {
        return new JsonResponse([
            'data' => [['id' => 1, 'customer' => 'Acme', 'margin' => 12, 'cost' => 88]],
            'meta' => ['cost' => 88],
        ]);
    }

    #[McpTool(description: 'Create an invoice.')]
    #[McpParam('note', withhold: true)]
    #[McpParam('customer', auditMask: true)]
    #[McpParam('lines.*.memo', auditMask: true)]
    public function store(InvoiceRequest $request): JsonResponse
    {
        return new JsonResponse(['data' => $request->validated()], 201);
    }
}
