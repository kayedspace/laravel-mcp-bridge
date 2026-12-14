<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Http\FormRequest;

/** Calls a tenant helper, which has nothing to answer with outside a tenant. */
class BookingRequest extends FormRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'practitioner_id' => ['required', 'uuid', RulesTenant::current()->exists('practitioners', 'id')],
            'note' => ['nullable', 'string', 'max:200'],
        ];
    }
}
