<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use KayedSpace\McpBridge\Attributes\McpTool;

/** Actions that validate inline, so their rules cannot be read ahead of a call. */
class OpenApiFallbackController
{
    #[McpTool(description: 'Add a lesson to a course.')]
    public function store(Request $request, int $course): JsonResponse
    {
        $request->validate(['title' => ['required', 'string']]);

        return new JsonResponse(['data' => [
            'course' => $course,
            'body' => $request->json()->all(),
            'query' => $request->query(),
        ]], 201);
    }

    #[McpTool(description: 'Browse the catalogue.')]
    public function browse(Request $request, ?string $section = null): JsonResponse
    {
        return new JsonResponse(['data' => ['section' => $section, 'q' => $request->query('q')]]);
    }

    #[McpTool(description: 'Archive a course.')]
    public function archive(Request $request, int $course): JsonResponse
    {
        return new JsonResponse(['data' => ['course' => $course]]);
    }
}
