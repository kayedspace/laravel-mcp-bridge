<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Security;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;

/**
 * The servers that sign people in for OAuth themselves, under
 * `servers.<key>.oauth`, and the scope that binds a token to one.
 *
 * Passport signs everyone in on one guard and issues a token any of the
 * application's MCP servers takes. A server with its own sign-in must take
 * only the tokens approved through it, and Passport carries nothing from
 * the approval to the token but its user id, its client and its scopes, so
 * the server travels as a scope. The middleware on Passport's routes adds it
 * and the endpoint checks it, and both ask here, so the two cannot disagree
 * about what binds a token to a server.
 */
class OAuthServers
{
    /** A token holding `mcp-bridge:server:<key>` was approved through that server's sign-in. */
    public const SCOPE = 'mcp-bridge:server:';

    /** The request attribute naming the server an approval is for, for the consent view. */
    public const ATTRIBUTE = 'mcp.server';

    public function __construct(
        protected Repository $config,
        protected Router $router,
        protected UrlGenerator $url,
        protected Redirector $redirect,
    ) {}

    /**
     * The server's own sign-in, or null when it has none and Passport's
     * applies, as before.
     *
     * @return array{guard: string|null, login: string|null}|null
     */
    public function signIn(string $server): ?array
    {
        $oauth = $this->config->get("mcp-bridge.servers.{$server}.oauth");

        if (! is_array($oauth)) {
            return null;
        }

        return [
            'guard' => is_string($oauth['guard'] ?? null) && $oauth['guard'] !== '' ? $oauth['guard'] : null,
            'login' => is_string($oauth['login'] ?? null) && $oauth['login'] !== '' ? $oauth['login'] : null,
        ];
    }

    /** @return list<string> the servers with a sign-in of their own */
    public function configured(): array
    {
        $servers = [];

        foreach (array_keys($this->config->array('mcp-bridge.servers', [])) as $server) {
            if ($this->signIn((string) $server) !== null) {
                $servers[] = (string) $server;
            }
        }

        return $servers;
    }

    /**
     * The server with its own sign-in that a resource indicator names, by
     * its path, as `laravel/mcp`'s metadata advertises it. Null for one
     * that names nothing, another server or none at all, which is
     * Passport's sign-in as before, never `default`'s.
     */
    public function named(mixed $resource): ?string
    {
        if (! is_string($resource) || $resource === '') {
            return null;
        }

        $path = '/'.trim((string) parse_url($resource, PHP_URL_PATH), '/');

        foreach ($this->configured() as $server) {
            $configured = $this->config->get("mcp-bridge.servers.{$server}.path");

            if (is_string($configured) && '/'.trim($configured, '/') === $path) {
                return $server;
            }
        }

        return null;
    }

    public function scope(string $server): string
    {
        return self::SCOPE.$server;
    }

    /**
     * The servers a token's scopes bind it to.
     *
     * @param  list<string>  $scopes
     * @return list<string>
     */
    public function bound(array $scopes): array
    {
        $servers = [];

        foreach ($scopes as $scope) {
            if (str_starts_with($scope, self::SCOPE)) {
                $servers[] = substr($scope, strlen(self::SCOPE));
            }
        }

        return $servers;
    }

    /**
     * Whether the caller's credential may be used on this server. A token
     * bound to a server is taken there only, and a server with its own
     * sign-in takes no OAuth token approved anywhere else, so leaving out
     * the resource indicator is not a way round it. What is not an OAuth
     * token, a package or Sanctum token or a session, is not this check's.
     */
    public function admits(Authenticatable $user, string $server): bool
    {
        $scopes = $this->oauthScopes($user);

        if ($scopes === null) {
            return true;
        }

        $bound = $this->bound($scopes);

        return $bound === [] ? $this->signIn($server) === null : in_array($server, $bound, true);
    }

    /**
     * The scopes of the Passport access token the caller came with, or null
     * when they came with something else.
     *
     * @return list<string>|null
     */
    protected function oauthScopes(Authenticatable $user): ?array
    {
        if (! class_exists(Passport::class) || ! method_exists($user, 'currentAccessToken')) {
            return null;
        }

        $token = $user->currentAccessToken();

        if (! $token instanceof AccessToken) {
            return null;
        }

        return array_values($token->oauth_scopes);
    }

    /**
     * The scopes Passport is told of for the servers with a sign-in of
     * their own, each described by the server's name, which is how a
     * consent screen that lists the scopes names the server.
     *
     * Told by `EnsureMcpAccess`, which also takes them out of what a client
     * asks for, so an application that leaves the middleware off Passport's
     * routes issues none, and its servers with a sign-in take no OAuth token.
     */
    public function registerScopes(): void
    {
        $scopes = [];

        foreach ($this->configured() as $server) {
            $name = $this->config->get("mcp-bridge.servers.{$server}.name");

            $scopes[$this->scope($server)] = __('mcp-bridge::oauth.scope', ['name' => is_string($name) && $name !== '' ? $name : $server]);
        }

        if ($scopes !== []) {
            Passport::tokensCan([...Passport::$scopes, ...$scopes]);
        }
    }

    /**
     * Where a guest is sent to sign in for the server the request names,
     * when that server names a page; otherwise null, and the application's
     * own guest redirect applies. The address of the approval is kept as
     * the intended one, as Laravel's guest redirect keeps it.
     */
    public function loginRedirect(Request $request): ?RedirectResponse
    {
        $server = $request->attributes->get(self::ATTRIBUTE);
        $login = is_string($server) ? ($this->signIn($server)['login'] ?? null) : null;

        if ($login === null || $request->expectsJson()) {
            return null;
        }

        return $this->redirect->guest($this->router->has($login) ? $this->url->route($login) : $this->url->to($login));
    }
}
