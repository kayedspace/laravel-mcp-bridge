<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Actions;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpInput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\CourseUpdateRequest;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;

/**
 * The common shape of a Laravel action, the one a controller and a Filament
 * action both call: the record, the validated FormRequest array, and who
 * acts. The request reads the bound record, as an update request does.
 */
#[McpTool(description: 'Rename a course.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
#[McpInput(CourseUpdateRequest::class)]
#[McpParam('actor', fromAuth: true)]
class RenameCourse
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function handle(Course $course, array $data, TestUser $actor): array
    {
        return ['course' => $course->getKey(), 'data' => $data, 'actor' => $actor->getKey()];
    }
}
