<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The scopes a person holds right now, whatever their token says.
 *
 * A token's scopes are fixed when it is issued, so taking someone's access
 * away used to mean finding and revoking each token they hold. Bind this and
 * every scope check also asks the person: a token holds a scope only when
 * the token and the person both hold it, so lowering someone's level narrows
 * their live tokens at the next call.
 *
 * It is also what makes OAuth usable: laravel/mcp grants every OAuth token
 * the one scope `mcp:use`, and a token holding only that holds whatever the
 * person holds.
 *
 * No default binding: without one, a token's own scopes decide, as before.
 */
interface GrantsMcpScopes
{
    /**
     * The scopes this person holds on this server, as scope names or
     * `Str::is` patterns. An empty list holds nothing. Null means no opinion
     * here, and the token's own scopes decide: never "everything".
     *
     * @return list<string>|null
     */
    public function for(Authenticatable $user, string $server): ?array;
}
