<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Reads the bound route model, the way an update request ignores its own row in a unique rule. */
class CourseUpdateRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:80', Rule::unique('courses', 'title')->ignore($this->route('course')->id)],
            'status' => ['sometimes', 'in:draft,published'],
        ];
    }
}
