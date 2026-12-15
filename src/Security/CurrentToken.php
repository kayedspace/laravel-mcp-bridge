<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

/**
 * The token a caller came with, as a model the audit can name and a queued
 * job can find again. The package's own token and Sanctum's are models
 * already. Passport 13 hands back an `AccessToken` that is not one and
 * carries only the token's id, so read as a model it was no token at all:
 * an OAuth call was audited with none, and a job it queued outlived the
 * token's revocation. Asked in one place, so the two cannot disagree.
 */
final class CurrentToken
{
    public static function of(Authenticatable $actor): ?Model
    {
        $mcp = method_exists($actor, 'currentMcpToken') ? $actor->currentMcpToken() : null;

        if ($mcp instanceof Model) {
            return $mcp;
        }

        // A model can carry both traits, so an absent package token falls
        // through rather than ending the search.
        $current = method_exists($actor, 'currentAccessToken') ? $actor->currentAccessToken() : null;

        if ($current instanceof Model) {
            return $current;
        }

        $id = $current instanceof AccessToken ? ($current->toArray()['oauth_access_token_id'] ?? null) : null;

        // No query: its type and id are all anyone asks of it here.
        return is_string($id) && $id !== ''
            ? Passport::token()->newInstance([], true)->forceFill([Passport::token()->getKeyName() => $id])
            : null;
    }
}
