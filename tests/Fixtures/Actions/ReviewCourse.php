<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Actions;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use RuntimeException;

/** Rules that throw, the way rules needing state nobody started do. */
#[McpTool(description: 'Review a course.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
class ReviewCourse
{
    public static bool $throws = false;

    /** @return array<string, string> */
    public function rules(): array
    {
        if (self::$throws) {
            throw new RuntimeException('No tenant has been started.');
        }

        return ['course_id' => 'required|integer'];
    }

    /** @return array<string, int> */
    public function handle(int $course_id): array
    {
        return ['course_id' => $course_id];
    }
}
