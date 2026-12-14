<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Actions;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpInput;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\CourseUpdateRequest;

/** A request field named like a parameter: `title` would mean two things. */
#[McpTool(description: 'Retitle a course.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
#[McpInput(CourseUpdateRequest::class)]
class RetitleCourse
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function handle(Course $course, array $data, string $title): array
    {
        return ['course' => $course->getKey(), 'title' => $title, 'data' => $data];
    }
}
