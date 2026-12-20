<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Security;

use Defuse\Crypto\Crypto;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Bridge\ScopeRepository as PassportScopeRepository;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use Throwable;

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
        protected Container $container,
    ) {}

    /**
     * Whether Passport finalizes scopes through this package's repository,
     * which keeps a server's scope. One the application binds in its place
     * may drop it, and the token would come out unbound.
     */
    public function keepsScopes(): bool
    {
        // Resolved as Passport resolves it, so the application's binding shows.
        return ! class_exists(PassportScopeRepository::class)
            || $this->container->call(fn (PassportScopeRepository $repository): bool => $repository instanceof ScopeRepository) === true;
    }

    /**
     * The scopes a refresh token or an authorization code carries, decrypted
     * as Passport decrypts it, or none when it cannot be read, which Passport
     * then refuses itself.
     *
     * @return list<string>
     */
    public function scopesOf(mixed $grant): array
    {
        try {
            $payload = json_decode(Crypto::decryptWithPassword(
                is_string($grant) ? $grant : '',
                Passport::tokenEncryptionKey($this->container->make(Encrypter::class)),
            ), true);
        } catch (Throwable) {
            return [];
        }

        $scopes = is_array($payload) && is_array($payload['scopes'] ?? null) ? $payload['scopes'] : [];

        return array_values(array_filter($scopes, 'is_string'));
    }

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
     * The server a resource indicator names, by its path, as `laravel/mcp`'s
     * metadata advertises it, with a sign-in of its own or not. Null for one
     * that names nothing or no server, never `default`.
     */
    public function named(mixed $resource): ?string
    {
        if (! is_string($resource) || $resource === '') {
            return null;
        }

        $path = '/'.trim((string) parse_url($resource, PHP_URL_PATH), '/');

        foreach (array_keys($this->config->array('mcp-bridge.servers', [])) as $server) {
            $configured = $this->config->get("mcp-bridge.servers.{$server}.path");

            if (is_string($configured) && '/'.trim($configured, '/') === $path) {
                return (string) $server;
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
     * Passport's access tokens issued to the people of this model's user
     * table, narrowed to one person with `where('user_id', ...)`.
     *
     * Passport keeps only the user id, which two user tables can share. A
     * token bound to a server belongs to that server's guard. An unbound one
     * belongs to its client's provider, or when the client names none, to
     * Passport's guard. Such a client's personal access and password tokens
     * are the `api` guard's provider's, though, so where that is another
     * provider, an unbound token from a client allowing either is nobody's.
     *
     * @return Builder<Token>
     */
    public function connections(Model $model): Builder
    {
        $providers = [];

        foreach ($this->config->array('auth.providers', []) as $name => $provider) {
            $class = is_array($provider) && ($provider['driver'] ?? null) === 'eloquent' ? ($provider['model'] ?? null) : null;

            if (is_string($class) && $model instanceof $class) {
                $providers[] = (string) $name;
            }
        }

        $consent = $this->providerOf($this->passportGuard());

        // Grant types come from `grant_types`, or on a table from before it,
        // from older columns, so the client model says, not a SQL predicate.
        $ambiguous = $consent === $this->providerOf('api') || ! in_array($consent, $providers, true) ? [] : Passport::client()->newQuery()->whereNull('provider')->get()
            ->filter(fn (Client $client): bool => $client->hasGrantType('personal_access') || $client->hasGrantType('password'))
            ->modelKeys();

        return Passport::token()->newQuery()->where(function (Builder $query) use ($providers, $consent, $ambiguous): void {
            $query->whereRaw('1 = 0');

            foreach ($this->configured() as $server) {
                if (in_array($this->providerOf($this->signIn($server)['guard'] ?? $this->passportGuard()), $providers, true)) {
                    $query->orWhereJsonContains('scopes', $this->scope($server));
                }
            }

            // A token bound to a server no longer configured is nobody's.
            $query->orWhere(fn (Builder $unbound) => $unbound
                ->where(fn (Builder $scopes) => $scopes->whereNull('scopes')->orWhere('scopes', 'not like', '%"'.self::SCOPE.'%'))
                ->where(fn (Builder $owner) => $owner
                    ->whereHas('client', fn (Builder $client) => $client->whereIn('provider', $providers))
                    ->when(in_array($consent, $providers, true), fn (Builder $owner) => $owner
                        ->orWhere(fn (Builder $consent) => $consent
                            ->whereHas('client', fn (Builder $client) => $client->whereNull('provider'))
                            ->whereNotIn('client_id', $ambiguous)))));
        });
    }

    /** The guard Passport signs people in on: its own setting, or the default guard. */
    protected function passportGuard(): string
    {
        $guard = $this->config->get('passport.guard');

        return is_string($guard) && $guard !== '' ? $guard : $this->config->string('auth.defaults.guard');
    }

    protected function providerOf(string $guard): ?string
    {
        $provider = $this->config->get("auth.guards.{$guard}.provider");

        return is_string($provider) ? $provider : null;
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
