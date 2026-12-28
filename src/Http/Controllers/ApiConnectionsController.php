<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Http\Concerns\ResolvesPanelUser;
use KayedSpace\McpBridge\Http\Resources\McpConnectionResource;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Security\OAuthServers;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The OAuth connections the Filament token pages list under a person's
 * tokens, as JSON: the Passport access tokens agents hold for the signed-in
 * person, and revoking one. Ignored by discovery, as the token endpoints are.
 */
#[McpIgnore]
final class ApiConnectionsController
{
    use ResolvesPanelUser;

    public function __construct(
        protected Gate $gate,
        protected OAuthServers $servers,
    ) {}

    /**
     * The person's live connections, newest first. Empty without Passport,
     * so a front end draws the same screen either way. Declared for an
     * OpenAPI generator, as the tokens list is.
     *
     * Live is an unrevoked access token that is unexpired or holds a refresh
     * token that can still renew it, the rows `passport:purge` keeps: with
     * short access tokens a client idle past one would otherwise leave the
     * list, and so the reach of revoking, while it can still come back.
     *
     * @response array{data: McpConnectionResource[]}
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->gate->authorize('viewAny', McpToken::class);

        if (! class_exists(Passport::class)) {
            return McpConnectionResource::collection([]);
        }

        $user = $this->user($request);
        $connections = $this->servers->connections($user)
            ->where('user_id', $user->getKey())
            ->where('revoked', false)
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', Date::now())
                ->orWhereHas('refreshToken', fn (Builder $refresh) => $refresh
                    ->where('revoked', false)
                    ->where(fn (Builder $refresh) => $refresh->whereNull('expires_at')->orWhere('expires_at', '>', Date::now()))))
            ->with('client')
            ->latest()
            ->get();

        // The last call each made, from the audit trail in one query, set
        // on the token only for it to be shown.
        $used = McpAuditEntry::query()
            ->where('token_type', Passport::token()->getMorphClass())
            ->whereIn('token_id', $connections->modelKeys())
            ->groupBy('token_id')
            ->selectRaw('token_id, max(created_at) as used')
            ->pluck('used', 'token_id');

        foreach ($connections as $connection) {
            $last = $used[$connection->getKey()] ?? null;

            $connection->setAttribute('last_used_at', is_string($last) ? Date::parse($last) : null);
        }

        return McpConnectionResource::collection($connections);
    }

    /**
     * Revoked with its refresh token, or the client would mint a new access
     * token at once. Found for anyone and then authorised, so someone
     * else's connection is a 403.
     */
    public function destroy(string $connection): McpConnectionResource
    {
        if (! class_exists(Passport::class)) {
            throw new NotFoundHttpException;
        }

        $token = Passport::token()->newQuery()->findOrFail($connection);

        $this->gate->authorize('revokeConnection', [McpToken::class, $token]);

        $token->revoke();
        Passport::refreshToken()->newQuery()->where('access_token_id', $token->getKey())->update(['revoked' => true]);

        return new McpConnectionResource($token);
    }
}
