<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

/**
 * Routes that declare no scope, for `security.default_scopes`. No shared
 * route points here; the tests that need it register their own.
 */
class LevelsController
{
    #[McpTool(name: 'levels_index')]
    public function index(): JsonResponse
    {
        return new JsonResponse(['data' => []]);
    }

    /** A GET that changes something, and says so. */
    #[McpTool(name: 'levels_recount')]
    #[IsReadOnly(false)]
    public function recount(): JsonResponse
    {
        return new JsonResponse(['data' => []]);
    }

    #[McpTool(name: 'levels_store')]
    public function store(): JsonResponse
    {
        return new JsonResponse(['data' => []], 201);
    }

    #[McpTool(name: 'levels_own')]
    #[McpScope('levels:own')]
    public function own(): JsonResponse
    {
        return new JsonResponse(['data' => []]);
    }
}
