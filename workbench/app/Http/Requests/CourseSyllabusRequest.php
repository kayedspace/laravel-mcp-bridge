<?php

declare(strict_types=1);

namespace Workbench\App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** A file rule is all it takes: the tool asks for an upload id. */
class CourseSyllabusRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return ['syllabus' => 'required|file|mimes:pdf,docx,txt|max:20480'];
    }
}
