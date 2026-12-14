<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Http\Middleware\Authorize;
use KayedSpace\McpBridge\Models\McpToken;

/**
 * Who may list, issue and revoke tokens through the token API. The panel
 * answers the same with its middleware and an owner-scoped lookup, which
 * makes someone else's token a 404; a JSON client is owed a 403 for a record
 * that is not theirs, and that answer is a policy's to give.
 *
 * Every ability starts from the rule every token screen asks, `viewMcpBridge`
 * or the local environment while the gate is undefined, so the API is never
 * open to someone the panel would turn away.
 */
final class McpTokenPolicy
{
    public function __construct(protected Authorize $authorize) {}

    public function viewAny(Authenticatable $user): bool
    {
        return $this->authorize->allows($user);
    }

    public function create(Authenticatable $user): bool
    {
        return $this->authorize->allows($user);
    }

    /**
     * Only the owner revokes. Matched on the same two columns the token list
     * is scoped by, so an equal id in another user table is not the owner.
     */
    public function delete(Authenticatable $user, McpToken $token): bool
    {
        if (! $user instanceof Model || ! $this->authorize->allows($user)) {
            return false;
        }

        $owner = $user->getKey();
        $holder = $token->getAttribute('tokenable_id');

        return $token->getAttribute('tokenable_type') === $user->getMorphClass()
            && is_scalar($owner) && is_scalar($holder)
            && (string) $owner === (string) $holder;
    }
}
