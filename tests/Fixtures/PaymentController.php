<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Opted in from `routes` entries, and answers with the idempotency header it received. */
class PaymentController
{
    public function index(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => ['key' => $request->header('Idempotency-Key')]]);
    }

    public function store(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => ['key' => $request->header('Idempotency-Key')]], 201);
    }
}
