<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Middleware;

use Closure;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\Request;
use KayedSpace\McpBridge\Security\ScopeGate;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The `accessMcp` gate, asked before a person approves an OAuth client.
 *
 * The gate already refuses every call from an account it turns away, but
 * Passport would still show that account the consent screen and issue a
 * token that can do nothing, which reads as a broken connection rather
 * than a refusal. On Passport's routes, through `passport.middleware`, it
 * answers 403 at the consent screen instead.
 *
 * The consent screen comes before any server is chosen, so an account
 * passes when the gate lets it use at least one configured server. A
 * request with nobody signed in passes: the token endpoint is the client's,
 * and the consent screen signs the person in first.
 */
final class EnsureMcpAccess
{
    public function __construct(
        protected Gate $gate,
        protected Repository $config,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $guard = $this->config->get('passport.guard');
        $user = $request->user(is_string($guard) ? $guard : null);

        if ($user === null || ! $this->gate->has(ScopeGate::ACCESS)) {
            return $next($request);
        }

        foreach (array_keys($this->config->array('mcp-bridge.servers', [])) as $server) {
            if ($this->gate->forUser($user)->allows(ScopeGate::ACCESS, [$server])) {
                return $next($request);
            }
        }

        throw new AccessDeniedHttpException('This account does not have access to MCP.');
    }
}
