<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\JsonResponse;
use KayedSpace\McpBridge\Attributes\McpTool;

/** Actions whose FormRequests read the bound model, the user or a tenant. */
class RequestStateController
{
    #[McpTool(description: 'Rename a course.')]
    public function update(CourseUpdateRequest $request, Course $course): JsonResponse
    {
        return new JsonResponse(['data' => ['id' => $course->getKey(), ...$request->validated()]]);
    }

    #[McpTool(description: 'Rename a course by its number.')]
    public function rename(CourseUpdateRequest $request, int $course): JsonResponse
    {
        return new JsonResponse(['data' => ['id' => $course, ...$request->validated()]]);
    }

    #[McpTool(description: 'Leave a note for a team.')]
    public function note(CourseNoteRequest $request): JsonResponse
    {
        return new JsonResponse(['data' => $request->validated()]);
    }

    #[McpTool(description: 'Book with a practitioner of this tenant.')]
    public function book(BookingRequest $request): JsonResponse
    {
        return new JsonResponse(['data' => $request->validated()]);
    }
}
