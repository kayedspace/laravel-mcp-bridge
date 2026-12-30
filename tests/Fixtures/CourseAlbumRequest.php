<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\File;

class CourseAlbumRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'photos' => 'array|max:3',
            'photos.*' => [File::types(['txt', 'png'])->max(64)],
            'details.caption' => 'nullable|string',
            'details.scan' => 'nullable|file|max:10',
        ];
    }
}
