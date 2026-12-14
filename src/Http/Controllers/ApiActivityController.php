<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Http\Concerns\ResolvesPanelUser;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Models\McpToken;

/**
 * The panel's activity page as JSON: the calls made as the signed-in user,
 * newest first, a page at a time. Ignored by discovery for the same reason
 * as the token endpoints: the audit trail is not a tool.
 */
#[McpIgnore]
final class ApiActivityController
{
    use ResolvesPanelUser;

    public function __construct(protected Gate $gate) {}

    /** @return LengthAwarePaginator<int, array<string, mixed>> */
    public function index(Request $request): LengthAwarePaginator
    {
        // Whoever may see their tokens may see what was done with them, so
        // it is the same question, asked of the same policy.
        $this->gate->authorize('viewAny', McpToken::class);

        return $this->callsOf($this->user($request))->latest('id')->paginate(25)->through($this->present(...));
    }

    /**
     * A call as the page shows it, field by field, so what an application
     * adds to the audit context stays in the trail and out of this response.
     * A token id is given only for a package token, the one kind the
     * caller's token list can name.
     *
     * @return array<string, mixed>
     */
    protected function present(McpAuditEntry $call): array
    {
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
