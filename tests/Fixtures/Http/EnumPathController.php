<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Http;

use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Tests\Fixtures\CourseStatus;
use KayedSpace\McpBridge\Tests\Fixtures\PageSize;

/** Actions for a route with `{course_status}` in its path, each typing it another way. */
class EnumPathController
{
    /** @return array{status: string} */
    public function camel(CourseStatus $courseStatus): array
    {
        return ['status' => $courseStatus->value];
    }

    public function snake(CourseStatus $course_status): void {}

    public function nullable(?CourseStatus $courseStatus = null): void {}

    public function wholeNumbers(PageSize $courseStatus): void {}

    #[McpParam('course_status', enum: ['draft', 'published'])]
    public function shortened(CourseStatus $courseStatus): void {}
}
