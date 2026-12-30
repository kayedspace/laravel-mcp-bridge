<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Actions;

use Illuminate\Http\UploadedFile;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpInput;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\CourseCoverRequest;

/** An action that takes what a FormRequest with a file validated. */
#[McpTool(name: 'action_cover_course', description: 'Give a course its cover.')]
#[McpScope('courses:write')]
#[McpAbility('publish-courses')]
#[McpInput(CourseCoverRequest::class)]
class CoverCourse
{
    /**
     * @param  array{cover: UploadedFile, caption?: string|null}  $data
     * @return array<string, mixed>
     */
    public function handle(array $data): array
    {
        return ['cover' => $data['cover']->getClientOriginalName(), 'caption' => $data['caption'] ?? null];
    }
}
