<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Http;

use Illuminate\Foundation\Http\FormRequest;

/** Validates its path parameter with the body, as a request that merges it in does. */
class ParcelRequest extends FormRequest
{
    /** @return array<string, string> */
    public function rules(): array
    {
        return ['parcel' => 'required|string', 'note' => 'required|string', 'weight' => 'integer|max:100'];
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['parcel' => $this->route('parcel')]);
    }
}
