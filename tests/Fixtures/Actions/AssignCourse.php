<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Course;

/**
 * Validated by its own rules, with a record, a user the agent names and the
 * caller: the rules describe `$data`, the signature everything else.
 */
#[McpTool(description: 'Assign a course to a member.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
#[McpParam('assignee', fromAuth: false)]
class AssignCourse
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return ['note' => 'required|string|max:120'];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function handle(Course $course, array $data, AgentUser $assignee, Authenticatable $by): array
    {
        return [
            'course' => $course->getKey(),
            'data' => $data,
            'assignee' => $assignee->getKey(),
            'by' => $by->getAuthIdentifier(),
        ];
    }
}
