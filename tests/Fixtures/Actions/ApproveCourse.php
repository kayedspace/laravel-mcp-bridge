<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Actions;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Course;

/** The caller as a particular kind of user, which not every caller is. */
#[McpTool(description: 'Approve a course.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
#[McpParam('reviewer', fromAuth: true)]
class ApproveCourse
{
    /** @return array<string, mixed> */
    public function handle(Course $course, AgentUser $reviewer): array
    {
        return ['course' => $course->getKey(), 'reviewer' => $reviewer->getKey()];
    }
}
