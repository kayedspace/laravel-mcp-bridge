<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Date;
use KayedSpace\McpBridge\Exceptions\JobNoLongerAuthorized;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Security\KillSwitch;
use KayedSpace\McpBridge\Security\ScopeGate;
use KayedSpace\McpBridge\Security\TokenScopes;

/**
 * Job middleware that asks again, when the job runs, whether the agent that
 * asked for it is still allowed to have it.
 *
 * A token is how an agent is switched off. Revoking one has to stop work the
 * agent has already queued, or the revocation only covers what it has not
 * got around to yet, which is the opposite of how anyone reads "revoked".
 * The kill switch, the `accessMcp` gate and a person's level are the other
 * ways, so what would turn the call away now stops the job too.
 *
 * Re-deriving the answer from the live Gate rather than carrying a signed
 * claim in the payload. A signature only proves the payload was not edited,
 * which the queue already assumes; asking the Gate again proves the authority
 * still exists, which is the thing actually in question.
 *
 * Laravel merges a job's `$middleware` property with whatever its own
 * `middleware()` returns, so this rides along without the job knowing.
 */
final readonly class ReauthorizesJob
{
    /**
     * @param  class-string<Authenticatable>  $actorType
     * @param  list<string>  $abilities
     * @param  string|null  $tokenType  the morph class of the token that queued it; null for a session user
     * @param  string|null  $server  the server the tool is served from; null when queued by v0.2.59 or earlier
     * @param  list<string>  $scopes
     */
    public function __construct(
        public string $tool,
        public string $actorType,
        public int|string $actorId,
        public array $abilities,
        public ?string $tokenType = null,
        public int|string|null $tokenId = null,
        public ?string $server = null,
        public array $scopes = [],
    ) {}

    public function handle(object $job, Closure $next): void
    {
        // Read with isset: a job an earlier release queued unserialises
        // without what that release did not carry, and is judged by the rest.
        $server = isset($this->server) ? $this->server : null;

        if (app(KillSwitch::class)->isOff($this->tool, 'job', (string) $server)) {
            throw JobNoLongerAuthorized::switchedOff($this->tool);
        }

        $actor = $this->actor();

        if ($actor === null) {
            // The account is gone, so there is nobody left to have authorised
            // this. Failing loudly rather than deleting it quietly, because a
            // job that vanishes is a job nobody investigates.
            throw JobNoLongerAuthorized::actorGone($this->tool, $this->actorId);
        }

        if (isset($this->tokenType, $this->tokenId) && ! $this->tokenLive($this->tokenType, $this->tokenId)) {
            throw JobNoLongerAuthorized::tokenRevoked($this->tool);
        }

        if ($server !== null) {
            $this->askThePerson($actor, $server);
        }

        foreach ($this->abilities as $ability) {
            if (! ScopeGate::allows($this->gate(), $actor, $ability)) {
                throw JobNoLongerAuthorized::abilityLost($this->tool, $ability);
            }
        }

        $next($job);
    }

    /**
     * What a call asks of the person rather than of the token. The token's
     * own scopes never change, and the worker has only its id: whether it
     * is still live is asked above.
     */
    protected function askThePerson(Authenticatable $actor, string $server): void
    {
        if ($this->gate()->has(ScopeGate::ACCESS) && $this->gate()->forUser($actor)->denies(ScopeGate::ACCESS, [$server])) {
            throw JobNoLongerAuthorized::accessLost($this->tool, $server);
        }

        $scope = app(TokenScopes::class)->lostBy($actor, $this->scopes, $server);

        if ($scope !== null) {
            throw JobNoLongerAuthorized::scopeLost($this->tool, $scope);
        }
    }

    protected function actor(): ?Authenticatable
    {
        if (! is_subclass_of($this->actorType, Model::class)) {
            return null;
        }

        $actor = $this->actorType::query()->find($this->actorId);

        return $actor instanceof Authenticatable ? $actor : null;
    }

    /**
     * Revoked, expired or deleted, which is how Sanctum revokes. The
     * package's own token says itself whether it can still be used.
     */
    protected function tokenLive(string $type, int|string $id): bool
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        if (! is_subclass_of($class, Model::class)) {
            return false;
        }

        $token = $class::query()->find($id);

        return match (true) {
            $token === null => false,
            $token instanceof McpToken => $token->isUsable(),
            // Passport marks a revoked token rather than deleting it.
            default => $token->getAttribute('revoked') !== true
                && ! $this->expired($token->getAttribute('expires_at'))
                && ! $this->expired($this->sanctumExpiry($token)),
        };
    }

    protected function expired(mixed $at): bool
    {
        return $at instanceof DateTimeInterface && $at <= Date::now();
    }

    /**
     * Sanctum's guard also refuses a token older than `sanctum.expiration`
     * minutes, whatever its own `expires_at` says, so the job does too.
     */
    protected function sanctumExpiry(Model $token): ?DateTimeInterface
    {
        $minutes = config('sanctum.expiration');
        $created = $token->getAttribute('created_at');

        if (! is_a($token, 'Laravel\Sanctum\PersonalAccessToken') || ! is_numeric($minutes) || ! $created instanceof DateTimeInterface) {
            return null;
        }

        return Date::instance($created)->addMinutes((int) $minutes);
    }

    protected function gate(): Gate
    {
        return app(Gate::class);
    }
}
