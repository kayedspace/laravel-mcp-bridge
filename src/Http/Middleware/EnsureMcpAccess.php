<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Middleware;

use Closure;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Http\Request;
use KayedSpace\McpBridge\Security\OAuthServers;
use KayedSpace\McpBridge\Security\ScopeGate;
use KayedSpace\McpBridge\Security\ScopeRepository;
use Laravel\Passport\Exceptions\OAuthServerException;
use League\OAuth2\Server\Exception\OAuthServerException as LeagueException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Passport's routes, for the MCP server an approval is for.
 *
 * The `accessMcp` gate already refuses every call from an account it turns
 * away, but Passport would still show that account the consent screen and
 * issue a token that can do nothing, which reads as a broken connection
 * rather than a refusal. So the gate is asked here too, and answers 403 at
 * the consent screen.
 *
 * A server with its own sign-in, `servers.<key>.oauth`, is named by the
 * client's resource indicator. For it this signs the person in on the
 * server's guard, asks the gate for that server, and binds the token to it
 * with a scope. The server is kept in the session with the approval Passport
 * puts on screen, keyed by its `authToken`, for the approve or deny that
 * answers it and carries no resource. A request naming no server is
 * Passport's own, as before: the gate passes an account it lets use at
 * least one server. A request with nobody signed in passes: the token
 * endpoint is the client's, and the consent screen signs the person in first.
 */
final class EnsureMcpAccess
{
    /** Where the server of the consent screen on show waits for its approve or deny. */
    public const SESSION = 'mcp-bridge.oauth_server';

    /** Passport's consent screen and its approve and deny. */
    protected const CONSENT = ['passport.authorizations.authorize', 'passport.authorizations.approve', 'passport.authorizations.deny'];

    public function __construct(
        protected Gate $gate,
        protected Repository $config,
        protected Auth $auth,
        protected OAuthServers $servers,
        protected LoggerInterface $logger,
    ) {}

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $named = $this->named($request);
        $server = $named !== null && $this->servers->signIn($named) !== null ? $named : null;

        $this->bindScopes($request, $server);

        $guard = $this->guard($request, $server);
        $previous = $this->config->get('auth.defaults.guard');

        // Refused rather than approved, since the token would come out unbound.
        if ($server !== null && ! $this->servers->keepsScopes()) {
            $this->refuse($request, new RuntimeException("The [{$server}] MCP server binds its tokens with a scope the application's own Passport ScopeRepository may drop. Extend ".ScopeRepository::class.' in that binding.'));
        }

        if ($server !== null) {
            $request->attributes->set(OAuthServers::ATTRIBUTE, $server);
        }

        // Passport signs in on the default guard once `passport.guard` is
        // null, both on the consent screen and on its approve and deny
        // routes, so the server's guard is made the default for this
        // request, and put back after it.
        if ($guard !== null) {
            $this->auth->shouldUse($guard);
        }

        // Passport's controller takes its guard when it is built, and a route
        // keeps the controller it built, under Octane across requests, so it
        // is built again for the guard this request signs in on.
        if ($this->servers->configured() !== [] && $request->routeIs(...self::CONSENT)) {
            $request->route()?->flushController();
        }

        $signsIn = $guard ?? $this->passportGuard();
        $pending = $request->hasSession() ? $request->session()->get('authToken') : null;

        try {
            // The gate is asked for the server the client names, with a sign-in
            // of its own or not, so nobody approves a client for one it denies.
            $this->authorize($request, $named, $signsIn);
            $this->approver($request, $signsIn);

            $response = $next($request);

            $this->remember($request, $named, $signsIn, $pending);

            return $response;
        } finally {
            if ($guard !== null && is_string($previous)) {
                $this->auth->shouldUse($previous);
            }

            $this->forget($request);
        }
    }

    /** The approval kept goes once Passport has taken its own, approved, denied or refused. */
    protected function forget(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $approval = $request->session()->get(self::SESSION);

        if (is_array($approval) && ($approval['auth_token'] ?? null) !== $request->session()->get('authToken')) {
            $request->session()->forget(self::SESSION);
        }
    }

    /**
     * The server this request is for: the one the consent screen's resource
     * indicator names, or on approve and deny, the one of the approval they
     * answer.
     */
    protected function named(Request $request): ?string
    {
        if ($request->routeIs('passport.authorizations.authorize')) {
            return $this->servers->named($request->query('resource'));
        }

        $approval = $this->approval($request);
        $server = $approval['server'] ?? null;

        return is_string($server) && $this->config->has("mcp-bridge.servers.{$server}") ? $server : null;
    }

    /**
     * What `remember()` kept of the approval an approve or deny answers, or
     * null when it answers another, which Passport then refuses.
     *
     * @return array<array-key, mixed>|null
     */
    protected function approval(Request $request): ?array
    {
        if (! $request->routeIs('passport.authorizations.approve', 'passport.authorizations.deny') || ! $request->hasSession()) {
            return null;
        }

        $approval = $request->session()->get(self::SESSION);
        $token = $request->input('auth_token');

        return is_array($approval) && is_string($token) && $token !== '' && ($approval['auth_token'] ?? null) === $token ? $approval : null;
    }

    /**
     * Keeps the server and the person with the approval Passport has just
     * put on screen, keyed by its `authToken`. A consent screen that fails,
     * or is skipped, leaves Passport's pending approval as it was, and so
     * this too.
     */
    protected function remember(Request $request, ?string $server, ?string $guard, mixed $pending): void
    {
        if (! $request->routeIs('passport.authorizations.authorize') || ! $request->hasSession()) {
            return;
        }

        $token = $request->session()->get('authToken');

        if (is_string($token) && $token !== $pending) {
            $request->session()->put(self::SESSION, ['auth_token' => $token, 'server' => $server, 'user' => $this->auth->guard($guard)->id()]);
        }
    }

    /**
     * Passport approves for the person the consent screen was shown to,
     * whoever is signed in by then, so someone else signed in on that guard
     * since is refused.
     */
    protected function approver(Request $request, ?string $guard): void
    {
        $approval = $request->routeIs('passport.authorizations.approve') ? $this->approval($request) : null;
        $id = $approval === null ? null : $this->auth->guard($guard)->id();
        $shownTo = $approval['user'] ?? null;

        if ($id !== null && (! is_scalar($shownTo) || (string) $id !== (string) $shownTo)) {
            $this->refuse($request, 'This approval was shown to someone else.');
        }
    }

    /**
     * Refused with a 403, or with the setup error given. An approve or deny
     * refused ends the approval it answers, Passport's with the one kept
     * here, so nobody answers it later.
     */
    protected function refuse(Request $request, string|RuntimeException $refusal): never
    {
        if ($request->hasSession() && $request->routeIs('passport.authorizations.approve', 'passport.authorizations.deny')) {
            $request->session()->forget(['authToken', 'authRequest', self::SESSION]);
        }

        throw is_string($refusal) ? new AccessDeniedHttpException($refusal) : $refusal;
    }

    /**
     * Only the server the request names may be bound to the token. A
     * server's scope a client asks for itself is taken out, wherever it
     * asks, so it cannot be had through another sign-in.
     */
    protected function bindScopes(Request $request, ?string $server): void
    {
        if ($this->servers->configured() === []) {
            return;
        }

        $this->servers->registerScopes();

        // Refused rather than issued, since the token would come out unbound.
        // The client is told its grant is no good, so it signs in again and
        // meets the consent screen's error; the log keeps the cause.
        if ($request->routeIs('passport.token') && ! $this->servers->keepsScopes()) {
            $grant = match ($request->input('grant_type')) {
                'refresh_token' => $request->input('refresh_token'),
                'authorization_code' => $request->input('code'),
                default => null,
            };

            if (($bound = $this->servers->bound($this->servers->scopesOf($grant))) !== []) {
                $this->logger->warning('Refused a token bound to the ['.implode(', ', $bound).'] MCP server: Passport is given a ScopeRepository that is not '.ScopeRepository::class.' or a subclass of it, and would issue the token unbound.');

                throw new OAuthServerException(LeagueException::invalidGrant('The token is bound to an MCP server that cannot issue it now.'));
            }
        }

        // A refresh that asks for fewer scopes could leave the server's
        // behind, and an unbound token is taken by a server without a
        // sign-in of its own, where its user id may be someone else. Asking
        // for nothing reissues every scope the token held.
        if ($request->routeIs('passport.token') && $request->input('grant_type') === 'refresh_token') {
            unset($request['scope']);
            $request->query->remove('scope');

            return;
        }

        foreach (['scope', 'scopes'] as $key) {
            $asked = $request->input($key);

            $kept = match (true) {
                is_string($asked) => implode(' ', $this->unbound(explode(' ', $asked))),
                is_array($asked) => $this->unbound($asked),
                default => null,
            };

            if ($kept === null) {
                continue;
            }

            if ($request->query->has($key)) {
                $request->query->set($key, $kept);
            }

            $request->merge([$key => $kept]);
        }

        if (! $request->routeIs('passport.authorizations.authorize')) {
            return;
        }

        if ($server !== null) {
            $asked = $request->query('scope');
            $scope = trim((is_string($asked) ? $asked : '').' '.$this->servers->scope($server));

            $request->query->set('scope', $scope);
            $request->merge(['scope' => $scope]);

            return;
        }

        // Passport skips the screen when a token for the same client and user
        // id already holds the scopes asked for, and a token approved through
        // a server's own sign-in holds them for someone else with that id.
        $asked = $request->query('prompt');
        $prompt = implode(' ', [...array_diff(explode(' ', is_string($asked) ? $asked : ''), ['', 'none', 'consent']), 'consent']);

        $request->query->set('prompt', $prompt);
        $request->merge(['prompt' => $prompt]);
    }

    /**
     * @param  array<array-key, mixed>  $scopes
     * @return list<string>
     */
    protected function unbound(array $scopes): array
    {
        return array_values(array_filter(
            $scopes,
            fn (mixed $scope): bool => is_string($scope) && $scope !== '' && ! str_starts_with($scope, OAuthServers::SCOPE),
        ));
    }

    /**
     * The guard the server signs people in on. Passport's routes take the
     * default guard only when `passport.guard` is null: a guard named there
     * is fixed on the approve route when the routes are registered, and the
     * person would approve on one guard and be checked on another. Refused
     * rather than worked round, because a token bound to a server but
     * approved on another guard is the very thing this prevents.
     */
    protected function guard(Request $request, ?string $server): ?string
    {
        if ($server === null) {
            return null;
        }

        $guard = $this->servers->signIn($server)['guard'] ?? null;
        $passport = $this->passportGuard();

        // Its tokens belong to this guard's people, so it is never guessed.
        if ($guard === null) {
            $this->refuse($request, new RuntimeException("The [{$server}] MCP server signs people in on no guard. Set servers.{$server}.oauth.guard."));
        }

        if ($passport !== null && $passport !== $guard) {
            $this->refuse($request, new RuntimeException("The [{$server}] MCP server signs people in on the [{$guard}] guard, which Passport follows only when passport.guard is null. Set passport.guard to null."));
        }

        return $guard;
    }

    protected function passportGuard(): ?string
    {
        $guard = $this->config->get('passport.guard');

        return is_string($guard) && $guard !== '' ? $guard : null;
    }

    /** The gate, for the server the request names, or for any server when it names none. */
    protected function authorize(Request $request, ?string $server, ?string $guard): void
    {
        $user = $request->user($guard);

        if ($user === null || ! $this->gate->has(ScopeGate::ACCESS)) {
            return;
        }

        $servers = $server === null ? array_keys($this->config->array('mcp-bridge.servers', [])) : [$server];

        foreach ($servers as $key) {
            if ($this->gate->forUser($user)->allows(ScopeGate::ACCESS, [(string) $key])) {
                return;
            }
        }

        $this->refuse($request, 'This account does not have access to MCP.');
    }
}
