<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Policies;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Http\Middleware\Authorize;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Security\OAuthServers;

/**
 * Who may list, issue and revoke tokens and OAuth connections through the
 * token API. The panel
 * answers the same with its middleware and an owner-scoped lookup, which
 * makes someone else's token a 404; a JSON client is owed a 403 for a record
 * that is not theirs, and that answer is a policy's to give.
 *
 * Every ability starts from the rule every token screen asks, `viewMcpBridge`
 * or the local environment while the gate is undefined, so the API is never
 * open to someone the panel would turn away.
 *
 * And from the credential: the API is a person's own screen, so a caller
 * signed in with a token it was not issued for is refused, or a token issued
 * for `orders:read`, or an agent's MCP token, could mint a wider one.
 */
final class McpTokenPolicy
{
    /** What a Sanctum or Passport token must carry to reach the token API. */
    public const ABILITY = 'mcp-bridge:tokens';

    public function __construct(
        protected Authorize $authorize,
        protected Repository $config,
        protected OAuthServers $servers,
    ) {}

    public function viewAny(Authenticatable $user): bool
    {
        return $this->allows($user);
    }

    /** Refused for everyone under `api.issue = false`, where tokens are handed out by someone else. */
    public function create(Authenticatable $user): bool
    {
        return $this->config->boolean('mcp-bridge.api.issue', true) && $this->allows($user);
    }

    /**
     * Only the person who approved an OAuth connection revokes it: one of
     * their own Passport tokens, by the rule the connection list reads.
     */
    public function revokeConnection(Authenticatable $user, Model $connection): bool
    {
        return $user instanceof Model
            && $this->allows($user)
            && $this->servers->connections($user)->where('user_id', $user->getKey())->whereKey($connection->getKey())->exists();
    }

    /**
     * Only the owner revokes. Matched on the same two columns the token list
     * is scoped by, so an equal id in another user table is not the owner.
     */
    public function delete(Authenticatable $user, McpToken $token): bool
    {
        if (! $user instanceof Model || ! $this->allows($user)) {
            return false;
        }

        $owner = $user->getKey();
        $holder = $token->getAttribute('tokenable_id');

        return $token->getAttribute('tokenable_type') === $user->getMorphClass()
            && is_scalar($owner) && is_scalar($holder)
            && (string) $owner === (string) $holder;
    }

    protected function allows(Authenticatable $user): bool
    {
        if (! $this->authorize->allows($user)) {
            return false;
        }

        if (method_exists($user, 'currentMcpToken') && $user->currentMcpToken() !== null) {
            return false;
        }

        // A session has no current token, and Sanctum's stand-in for one, its
        // TransientToken, can do anything: both are the person themselves.
        if (! method_exists($user, 'currentAccessToken') || $user->currentAccessToken() === null) {
            return true;
        }

        return method_exists($user, 'tokenCan') && $user->tokenCan(self::ABILITY) === true;
    }
}
