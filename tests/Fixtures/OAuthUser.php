<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

/**
 * A caller holding a Passport-shaped token: `token()` hands back an object
 * whose `scopes` list the guard can read, beside `tokenCan()`.
 */
class OAuthUser extends TestUser
{
    /** @param list<string> $scopes */
    public function __construct(
        protected array $scopes = ['mcp:use'],
        int $id = 1,
    ) {
        parent::__construct($id);
    }

    public function token(): object
    {
        return (object) ['scopes' => $this->scopes];
    }

    public function tokenCan(string $scope): bool
    {
        return in_array('*', $this->scopes, true) || in_array($scope, $this->scopes, true);
    }
}
