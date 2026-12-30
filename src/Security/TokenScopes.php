<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Security;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Contracts\GrantsMcpScopes;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Server\ServerKeyResolver;
use Laravel\Mcp\Server\Registrar;

/**
 * Whether a token holds a scope.
 *
 * Smaller than the gate on purpose. The gate answers a whole question about
 * a tool, kill switch and abilities and rate limit and confirmation
 * included, and it needs an encrypter to do it. An app resource asks only
 * the scope part, and making it depend on the gate to get there drags the
 * rest along for nothing.
 *
 * The rule that matters is here rather than in either caller: a guard that
 * cannot report token abilities fails closed. Two implementations of that
 * would be two chances to get it the wrong way round.
 *
 * The package's own token is asked first, through `currentMcpToken()`, a
 * name nothing else declares. Sanctum's trait declares `tokenCan()`, and a
 * trait of ours declaring it too made the two a fatal collision on the one
 * model every application adds both to. So `tokenCan()` is only ever a
 * fallback here, for a Sanctum or Passport user, and never ours.
 *
 * With `GrantsMcpScopes` bound, the person is asked too, in both branches, so
 * a scope is held only when the token and the person both hold it.
 */
class TokenScopes
{
    /**
     * What each person was found to hold while one message is handled, by
     * person and server, and null while none is.
     *
     * @var array<string, list<string>|null>|null
     */
    protected ?array $people = null;

    public function __construct(
        protected Container $container,
        protected ServerKeyResolver $servers,
    ) {}

    /**
     * Runs the work, asking what a person holds once per server for all the
     * tools it lists: a list asks about every tool, and an application's
     * answer is often a query. For one message and never longer, because a
     * stdio process and an Octane worker outlive a person's level.
     *
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function remembering(callable $work): mixed
    {
        $outer = $this->people;
        $this->people = [];

        try {
            return $work();
        } finally {
            $this->people = $outer;
        }
    }

    /**
     * The reason these scopes are not held, or null when they are.
     *
     * `$subject` only shapes the sentence, because the same refusal reads
     * differently for a tool and for a resource. `$server` is the one the
     * person is asked about: a tool's own, or else the one this connection
     * is talking to. `$listing` may answer from what this message already
     * found the person to hold; whatever lets something run never does.
     *
     * @param  list<string>  $scopes
     */
    public function refusalFor(array $scopes, ?Authenticatable $actor, string $subject = 'tool', ?string $server = null, bool $listing = false): ?string
    {
        if ($scopes === []) {
            return null;
        }

        $needs = "This {$subject} needs the scope ".implode(' and ', $scopes);

        if ($actor === null) {
            return $needs.', and the caller is not authenticated.';
        }

        $person = $this->person($actor, $server ?? $this->servers->current(), $listing);
        $token = method_exists($actor, 'currentMcpToken') ? $actor->currentMcpToken() : null;

        if ($token instanceof McpToken) {
            return $this->missing($scopes, $this->held(fn (string $scope): bool => $token->can($scope), $token->scopes, $person), $subject);
        }

        // Sanctum and Passport both answer this; a guard that cannot report
        // token abilities fails closed rather than being assumed to allow.
        if (! method_exists($actor, 'tokenCan')) {
            // A user read from a session or a factory carries no credential,
            // and answering yes would turn a token check into no check.
            return method_exists($actor, 'currentMcpToken')
                ? $needs.', and the caller holds no token.'
                : $needs.', but the current guard cannot report token abilities.';
        }

        return $this->missing($scopes, $this->held(fn (string $scope): bool => $actor->tokenCan($scope) === true, $this->listed($actor), $person), $subject);
    }

    /**
     * Held by the token and, when the person was asked, by the person too.
     *
     * A token whose only scope is `mcp:use`, which is all laravel/mcp's OAuth
     * ever grants, holds whatever the person holds. Only when the person was
     * asked: with no answer it holds `mcp:use` and nothing a tool asks for.
     * Only when its whole list reads as exactly that, so a `*` token, which
     * also answers yes to `mcp:use`, is still bounded by its own list.
     *
     * @param  callable(string): bool  $token
     * @param  list<string>|null  $listed  the token's own list, when it can be read
     * @param  list<string>|null  $person
     * @return callable(string): bool
     */
    protected function held(callable $token, ?array $listed, ?array $person): callable
    {
        if ($person === null) {
            return $token;
        }

        // The scope that binds a token to its server grants nothing, so it
        // does not stop the token delegating.
        $delegates = $listed !== null && array_values(array_filter(
            $listed,
            fn (string $scope): bool => ! str_starts_with($scope, OAuthServers::SCOPE),
        )) === [Registrar::OAUTH_SCOPE];

        return fn (string $scope): bool => ($delegates || $token($scope)) && $this->grants($person, $scope);
    }

    /** @param  list<string>  $granted */
    protected function grants(array $granted, string $scope): bool
    {
        foreach ($granted as $pattern) {
            if ($pattern === $scope || Str::is($pattern, $scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Asked again for every call that runs, so a level lowered a moment ago
     * narrows the next one, and once per message for the tools it lists.
     *
     * @return list<string>|null
     */
    protected function person(Authenticatable $actor, string $server, bool $listing): ?array
    {
        if (! $this->container->bound(GrantsMcpScopes::class)) {
            return null;
        }

        // The class beside the id: two user models share ids.
        $id = $actor->getAuthIdentifier();
        $key = implode('|', [$actor::class, is_scalar($id) ? (string) $id : '', $server]);

        if ($listing && $this->people !== null && array_key_exists($key, $this->people)) {
            return $this->people[$key];
        }

        $scopes = $this->container->make(GrantsMcpScopes::class)->for($actor, $server);
        $held = $scopes === null ? null : array_values(array_filter($scopes, is_string(...)));

        if ($this->people !== null) {
            $this->people[$key] = $held;
        }

        return $held;
    }

    /**
     * The scope list of a Sanctum or Passport token, when it can be read:
     * Sanctum's `abilities`, Passport's `scopes`, or `oauth_scopes` on the
     * token object newer Passport versions hand back. Null when none reads,
     * and then nothing is delegated to the person.
     *
     * @return list<string>|null
     */
    protected function listed(Authenticatable $actor): ?array
    {
        $token = match (true) {
            method_exists($actor, 'currentAccessToken') => $actor->currentAccessToken(),
            method_exists($actor, 'token') => $actor->token(),
            default => null,
        };

        if (! is_object($token)) {
            return null;
        }

        foreach (['abilities', 'scopes', 'oauth_scopes'] as $property) {
            $value = $token->{$property} ?? null;

            if (is_array($value)) {
                return array_values(array_filter($value, is_string(...)));
            }
        }

        return null;
    }

    /**
     * The first of these scopes the person does not hold now, whatever their
     * token says, or null. For a queued job: the worker has the person and
     * not the token's answer. Nobody is asked while `GrantsMcpScopes` is not
     * bound.
     *
     * @param  list<string>  $scopes
     */
    public function lostBy(Authenticatable $actor, array $scopes, string $server): ?string
    {
        $person = $this->person($actor, $server, listing: false);

        if ($person === null) {
            return null;
        }

        foreach ($scopes as $scope) {
            if (! $this->grants($person, $scope)) {
                return $scope;
            }
        }

        return null;
    }

    /** @param list<string> $scopes */
    public function holds(?Authenticatable $actor, array $scopes, string $subject = 'tool'): bool
    {
        return $this->refusalFor($scopes, $actor, $subject) === null;
    }

    /**
     * @param  list<string>  $scopes
     * @param  callable(string): bool  $held
     */
    protected function missing(array $scopes, callable $held, string $subject): ?string
    {
        foreach ($scopes as $scope) {
            if (! $held($scope)) {
                return "This {$subject} needs the scope [{$scope}].";
            }
        }

        return null;
    }
}
