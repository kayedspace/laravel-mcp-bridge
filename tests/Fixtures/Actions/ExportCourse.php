<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Actions;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;

/**
 * A user parameter nobody said anything about: the caller, or someone the
 * agent picks? Refused until the code says. Its rules do not change that.
 */
#[McpTool(description: 'Export a course for a user.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
class ExportCourse
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return ['user' => 'required|integer'];
    }

    /** @return array<string, mixed> */
    public function handle(Course $course, TestUser $user): array
    {
        return ['course' => $course->getKey(), 'user' => $user->getKey()];
    }
}
