<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;
use KayedSpace\McpBridge\Security\OAuthServers;
use Laravel\Passport\Token;

/**
 * An OAuth connection, a Passport access token an agent holds for the
 * person, as the token API shows it. The scope that binds it to a server is
 * shown as the server, and `last_used_at` is the last call the audit trail
 * records for it, which the list sets on the token before it is shown.
 *
 * A field read through getAttribute() or a relation has no type an OpenAPI
 * generator can find, so those say theirs in a bare `@var` above them: a
 * word after the type would be published as the field's description.
 *
 * @mixin Token
 */
final class McpConnectionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $scopes = array_values(array_filter((array) $this->getAttribute('scopes'), is_string(...)));
        $server = array_values(array_filter($scopes, fn (string $scope): bool => str_starts_with($scope, OAuthServers::SCOPE)));

        return [
            'id' => $this->id,
            /** @var string|null */
            'client' => $this->client?->getAttribute('name'),
            /** @var list<string> */
            'scopes' => array_values(array_diff($scopes, $server)),
            'server' => $server === [] ? null : substr($server[0], strlen(OAuthServers::SCOPE)),
            /** @var Carbon|null */
            'last_used_at' => $this->getAttribute('last_used_at'),
            'expires_at' => $this->expires_at, // @phpstan-ignore property.notFound
            /** @var Carbon|null */
            'connection_expires_at' => $this->getAttribute('connection_expires_at'),
            'created_at' => $this->created_at, // @phpstan-ignore property.notFound
        ];
    }
}
