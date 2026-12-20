<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Http\Concerns\ResolvesPanelUser;
use KayedSpace\McpBridge\Http\Resources\McpActivityResource;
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

    /**
     * Laravel's paginator as it is, with each call as a resource, so the
     * answer keeps its shape and still describes its items.
     *
     * @return LengthAwarePaginator<int, McpActivityResource>
     */
    public function index(Request $request): LengthAwarePaginator
    {
        // Whoever may see their tokens may see what was done with them, so
        // it is the same question, asked of the same policy.
        $this->gate->authorize('viewAny', McpToken::class);

        return $this->callsOf($this->user($request))->latest('id')->paginate(25)
            ->through(fn (McpAuditEntry $call): McpActivityResource => new McpActivityResource($call));
    }
}
