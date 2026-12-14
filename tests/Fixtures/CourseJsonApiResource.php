<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\JsonApi\JsonApiResource;

/** @mixin Course */
class CourseJsonApiResource extends JsonApiResource
{
    protected bool $includesPreviouslyLoadedRelationships = true;

    public function toType(Request $request): string
    {
        return 'courses';
    }

    /** @return array<string, mixed> */
    public function toAttributes(Request $request): array
    {
        return $this->resource->only(['title', 'status']);
    }

    /** @return array<string, class-string> */
    public function toRelationships(Request $request): array
    {
        return ['lessons' => LessonJsonApiResource::class];
    }
}
