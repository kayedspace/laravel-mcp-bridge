<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use KayedSpace\McpBridge\Models\McpToken;

/**
 * A package token as the token API shows it, field by field, so a column the
 * table gains, the hash among them, is never published by accident, and an
 * OpenAPI generator reading the API can describe it.
 *
 * @property McpToken $resource
 */
final class McpTokenResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $token = $this->resource;

        return [
            'id' => $token->getKey(),
            'name' => $token->name,
            'scopes' => $token->scopes,
            'client' => $token->client,
            'usable' => $token->isUsable(),
            'last_used_at' => $token->last_used_at,
            'expires_at' => $token->expires_at,
            'revoked_at' => $token->revoked_at,
            'created_at' => $token->getAttribute('created_at'),
        ];
    }
}
