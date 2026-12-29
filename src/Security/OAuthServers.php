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
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\Date;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Bridge\ScopeRepository as PassportScopeRepository;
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
     * Passport keeps only the user id, which two user tables can share, so
     * ownership is read from what is stored and configured, never guessed.
     * The model is matched by its exact class and table against every user
     * provider. A token bound to a server belongs to the provider of that
     * server's `oauth.guard`. An unbound one belongs to its user id only
     * where every user provider reads the same class and table; anywhere
     * else it is nobody's here, and Passport still revokes it.
     *
     * @return Builder<Token>
     */
    public function connections(Model $model): Builder
    {
        $identities = $this->identities();
        $mine = array_map('strval', array_keys($identities, [$model::class, $model->getTable()], true));

        return Passport::token()->newQuery()->where(function (Builder $query) use ($identities, $mine): void {
            $query->whereRaw('1 = 0');

            foreach ($this->configured() as $server) {
                if (in_array($this->providerOf($this->signIn($server)['guard'] ?? null), $mine, true)) {
                    $query->orWhereJsonContains('scopes', $this->scope($server));
                }
            }

            // A token bound to a server no longer configured is nobody's.
            if ($mine !== [] && count($mine) === count($identities)) {
                $query->orWhere(fn (Builder $unbound) => $unbound->whereNull('scopes')->orWhere('scopes', 'not like', '%"'.self::SCOPE.'%'));
            }
        });
    }

    /**
     * A refresh replaces the access token, so the listed id identifies the
     * client and account whose grants must be revoked. The supplied scope
     * keeps equal user ids from different providers apart.
     *
     * @param  Builder<Token>  $connections
     */
    public function revokeConnection(Token $token, Builder $connections): void
    {
        $tokens = (clone $connections)->where('user_id', $token->getAttribute('user_id'))
            ->where('client_id', $token->getAttribute('client_id'));

        // A custom policy may authorise a token outside the known account
        // scope. Its decision cannot establish ownership of sibling tokens.
        if (! (clone $tokens)->whereKey($token->getKey())->exists()) {
            $tokens = $token->newQuery()->whereKey($token->getKey());
        }

        $token->getConnection()->transaction(function () use ($token, $tokens): void {
            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', (clone $tokens)->select($token->getQualifiedKeyName()))
                ->update(['revoked' => true]);

            $tokens->where('revoked', false)->update(['revoked' => true]);
        });
    }

    /**
     * @param  Builder<Token>  $connections
     * @return Builder<Token>
     */
    public function liveConnections(Builder $connections): Builder
    {
        return $connections->where('revoked', false)
            ->where(fn (Builder $query) => $query
                ->whereNull('expires_at')
                ->orWhere('expires_at', '>', Date::now())
                ->orWhereHas('refreshToken', fn (Builder $refresh) => $refresh
                    ->where('revoked', false)
                    ->where(fn (Builder $refresh) => $refresh->whereNull('expires_at')->orWhere('expires_at', '>', Date::now()))));
    }

    /**
     * Aggregate within the existing account scope so the same numeric user
     * id in another provider cannot reveal or extend a connection's expiry.
     *
     * @param  Builder<Token>  $connections
     * @return Builder<Token>
     */
    public function withConnectionExpiry(Builder $connections): Builder
    {
        $token = $connections->getModel();
        $refreshTokens = Passport::refreshToken()->newQuery()
            ->where('revoked', false)
            ->where(fn (Builder $refresh) => $refresh->whereNull('expires_at')->orWhere('expires_at', '>', Date::now()))
            ->select(['access_token_id as refresh_access_token_id', 'expires_at as refresh_expires_at']);

        $expiry = (clone $connections)->reorder()
            ->leftJoinSub($refreshTokens, 'connection_refresh_tokens', $token->getQualifiedKeyName(), '=', 'refresh_access_token_id')
            ->groupBy('client_id', 'user_id')
            ->select(['client_id as connection_client_id', 'user_id as connection_user_id'])
            // Passport checks refresh revocation separately from access revocation.
            // Count the joined id so absence of a refresh is distinct from no expiry.
            ->selectRaw('case
                when max(case when revoked = ? and expires_at is null then 1 else 0 end) = 1
                    or count(refresh_expires_at) < count(refresh_access_token_id) then null
                else coalesce(max(refresh_expires_at), max(case when revoked = ? then expires_at end))
                end as connection_expires_at', [false, false]);

        return $connections->leftJoinSub($expiry, 'connection_expiry', fn (JoinClause $join) => $join
            ->on($token->qualifyColumn('client_id'), '=', 'connection_expiry.connection_client_id')
            ->on($token->qualifyColumn('user_id'), '=', 'connection_expiry.connection_user_id'))
            ->select($token->qualifyColumn('*'), 'connection_expiry.connection_expires_at')
            ->withCasts(['connection_expires_at' => 'datetime']);
    }

    /**
     * The class and table each user provider signs people in from, the ones
     * `auth.providers` lists and the ones a guard names, or null for one that
     * is not an Eloquent model or cannot be built.
     *
     * @return array<array-key, array{class-string<Model>, string}|null>
     */
    protected function identities(): array
    {
        $providers = array_keys($this->config->array('auth.providers', []));

        foreach ($this->config->array('auth.guards', []) as $guard) {
            if (is_array($guard) && is_string($guard['provider'] ?? null)) {
                $providers[] = $guard['provider'];
            }
        }

        $identities = [];

        foreach (array_unique($providers) as $provider) {
            $config = $this->config->get("auth.providers.{$provider}");
            $class = is_array($config) && ($config['driver'] ?? null) === 'eloquent' ? ($config['model'] ?? null) : null;

            try {
                $identities[$provider] = is_string($class) && is_a($class, Model::class, true) ? [$class, (new $class)->getTable()] : null;
            } catch (Throwable) {
                // A model that needs context to be built matches nobody.
                $identities[$provider] = null;
            }
        }

        return $identities;
    }

    protected function providerOf(?string $guard): ?string
    {
        $provider = $guard === null ? null : $this->config->get("auth.guards.{$guard}.provider");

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
