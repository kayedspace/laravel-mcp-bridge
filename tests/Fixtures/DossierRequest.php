<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;

class DossierRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'meta' => 'array', 'meta.label' => 'string', 'meta.owner' => 'integer', 'meta.photo' => 'image',
            'meta.pages' => 'list', 'meta.pages.*' => 'array', 'meta.pages.*.title' => 'string', 'meta.pages.*.scan' => 'image',
            'lines' => 'list', 'lines.*' => 'array', 'lines.*.name' => 'string', 'lines.*.owner' => 'integer',
        ];
    }
}
