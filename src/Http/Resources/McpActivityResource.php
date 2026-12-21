<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Models\McpToken;

/**
 * A call as the token API's activity list shows it, field by field, so what
 * an application adds to the audit context stays in the trail and out of
 * this answer. A token id is given only for a package token, the one kind
 * the caller's token list can name.
 *
 * @mixin McpAuditEntry
 */
final class McpActivityResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tool' => $this->tool,
            'outcome' => $this->outcome,
            'error_code' => $this->error_code,
            'credential' => $this->credential,
            'token_id' => $this->token_type === (new McpToken)->getMorphClass() ? $this->token_id : null,
            'client' => $this->client,
            'duration_ms' => $this->duration_ms,
            'arguments' => $this->arguments,
            'created_at' => $this->created_at,
        ];
    }
}
