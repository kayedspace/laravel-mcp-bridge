<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use KayedSpace\McpBridge\Security\OAuthServers;
use Laravel\Passport\Token;

/**
 * An OAuth connection, a Passport access token an agent holds for the
 * person, as the token API shows it. The scope that binds it to a server is
 * shown as the server, and `last_used_at` is the last call the audit trail
 * records for it, which the list sets on the token before it is shown.
 *
 * @property Token $resource
 */
final class McpConnectionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $token = $this->resource;
        $scopes = array_values(array_filter((array) $token->getAttribute('scopes'), is_string(...)));
        $server = array_values(array_filter($scopes, fn (string $scope): bool => str_starts_with($scope, OAuthServers::SCOPE)));

        return [
            'id' => $token->id,
            'client' => $token->client?->getAttribute('name'),
            'scopes' => array_values(array_diff($scopes, $server)),
            'server' => $server === [] ? null : substr($server[0], strlen(OAuthServers::SCOPE)),
            'last_used_at' => $token->getAttribute('last_used_at'),
            'expires_at' => $token->expires_at, // @phpstan-ignore property.notFound
            'created_at' => $token->created_at, // @phpstan-ignore property.notFound
        ];
    }
}
