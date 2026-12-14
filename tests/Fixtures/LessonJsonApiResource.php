<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/** @mixin Lesson */
class LessonJsonApiResource extends JsonApiResource
{
    public function toType(Request $request): string
    {
        return 'lessons';
    }

    /** @return array<string, mixed> */
    public function toAttributes(Request $request): array
    {
        return $this->resource->only(['title', 'password']);
    }
}
