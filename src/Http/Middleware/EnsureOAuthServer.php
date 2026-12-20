<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use KayedSpace\McpBridge\Security\OAuthServers;
use Symfony\Component\HttpFoundation\Response;

/**
 * An OAuth token on the server it was approved for, and on no other.
 *
 * Put after every server's own middleware when its endpoint is registered,
 * so it runs once the caller is authenticated and covers every method the
 * endpoint answers: listing, calls, resources, uploads. Unauthenticated
 * rather than forbidden, so `laravel/mcp` adds the challenge that points the
 * client at this server's sign-in.
 */
final class EnsureOAuthServer
{
    public function __construct(protected OAuthServers $servers) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next, string $server): Response
    {
        $user = $request->user();

        if ($user !== null && ! $this->servers->admits($user, $server)) {
            return new JsonResponse(['message' => 'This token was approved for another MCP server. Sign in to this one.'], 401);
        }

        return $next($request);
    }
}
