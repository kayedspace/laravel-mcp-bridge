<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;

class InvoiceRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return [
            'customer' => 'required|string',
            'discount' => 'nullable|numeric',
            'note' => 'nullable|string',
            'lines' => 'array',
            'lines.*.item' => 'string',
            'lines.*.price' => 'numeric',
        ];
    }
}
