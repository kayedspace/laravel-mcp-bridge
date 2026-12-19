<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Security;

use Laravel\Passport\Bridge\ScopeRepository as PassportScopeRepository;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

/**
 * Passport's scope repository, keeping a server's scope through the
 * client's own list of allowed scopes.
 *
 * Passport drops every scope a client's `scopes` column does not list, and
 * a client that lists `mcp:use` would lose `mcp-bridge:server:<key>` with
 * it, coming out of a server's own sign-in unbound. That scope narrows a
 * token rather than widening it, so it is kept whatever the client lists;
 * `EnsureMcpAccess` still decides whether a request may carry one at all.
 */
class ScopeRepository extends PassportScopeRepository
{
    public function finalizeScopes(
        array $scopes,
        string $grantType,
        ClientEntityInterface $clientEntity,
        ?string $userIdentifier = null,
        ?string $authCodeId = null
    ): array {
        $finalized = parent::finalizeScopes($scopes, $grantType, $clientEntity, $userIdentifier, $authCodeId);
        $kept = array_map(fn (ScopeEntityInterface $scope): string => $scope->getIdentifier(), $finalized);

        foreach ($scopes as $scope) {
            $identifier = $scope->getIdentifier();

            if (str_starts_with($identifier, OAuthServers::SCOPE) && $this->getScopeEntityByIdentifier($identifier) !== null && ! in_array($identifier, $kept, true)) {
                $finalized[] = $scope;
                $kept[] = $identifier;
            }
        }

        return $finalized;
    }
}
