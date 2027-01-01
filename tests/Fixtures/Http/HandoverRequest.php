<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Http;

use Illuminate\Foundation\Http\FormRequest;

class HandoverRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'meta' => 'array', 'meta.label' => 'string', 'meta.owner' => 'integer', 'meta.internal' => 'string',
            'meta.pin' => 'string|confirmed', 'lines' => 'list', 'lines.*' => 'array', 'lines.*.name' => 'string', 'lines.*.owner' => 'integer', 'lines.*.internal' => 'string',
        ];
    }
}
