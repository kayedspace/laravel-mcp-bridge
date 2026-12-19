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
 * @property McpAuditEntry $resource
 */
final class McpActivityResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $call = $this->resource;

        return [
            'id' => $call->getKey(),
            'tool' => $call->tool,
            'outcome' => $call->outcome,
            'error_code' => $call->getAttribute('error_code'),
            'credential' => $call->credential,
            'token_id' => $call->token_type === (new McpToken)->getMorphClass() ? $call->token_id : null,
            'client' => $call->getAttribute('client'),
            'duration_ms' => $call->getAttribute('duration_ms'),
            'arguments' => $call->arguments,
            'created_at' => $call->created_at,
        ];
    }
}
