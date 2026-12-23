<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use KayedSpace\McpBridge\Models\McpToken;

/**
 * A package token as the token API shows it, field by field, so a column the
 * table gains, the hash among them, is never published by accident, and an
 * OpenAPI generator reading the API can describe it. `scopes` says its type
 * in a bare `@var`, because the column's cast says only array, and a word
 * after the type would be published as the field's description.
 *
 * @mixin McpToken
 */
final class McpTokenResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            /** @var list<string> */
            'scopes' => $this->scopes,
            'client' => $this->client,
            'usable' => $this->isUsable(),
            'last_used_at' => $this->last_used_at,
            'expires_at' => $this->expires_at,
            'revoked_at' => $this->revoked_at,
            'created_at' => $this->created_at,
        ];
    }
}
