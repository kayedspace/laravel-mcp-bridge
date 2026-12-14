<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Reads the signed-in user, the way an ownership-scoped exists rule does. */
class CourseNoteRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'note' => ['required', 'string', 'max:200'],
            'team_id' => ['required', Rule::exists('teams', 'id')->where('owner_id', $this->user()->getAuthIdentifier())],
        ];
    }
}
