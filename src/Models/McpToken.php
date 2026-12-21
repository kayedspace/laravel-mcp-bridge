<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Models;

use Carbon\CarbonInterface;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use InvalidArgumentException;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\NewMcpToken;
use KayedSpace\McpBridge\Exceptions\TokenCannotBeBound;
use KayedSpace\McpBridge\Models\Concerns\OnBridgeConnection;
use KayedSpace\McpBridge\Policies\McpTokenPolicy;
use KayedSpace\McpBridge\Support\Duration;

/**
 * A token an agent connects with.
 *
 * The token itself is never stored, only its hash, so a leaked database row
 * cannot be used as a credential. The plain text exists once, in the result of
 * `issue()`, and whoever asked for it is the only one who will ever see it.
 *
 * @property int $id
 * @property string $name
 * @property string $token
 * @property list<string> $scopes
 * @property string|null $client
 * @property string|null $binding
 * @property CarbonInterface|null $last_used_at
 * @property CarbonInterface|null $expires_at
 * @property CarbonInterface|null $revoked_at
 * @property CarbonInterface|null $created_at
 */
#[UsePolicy(McpTokenPolicy::class)]
class McpToken extends Model
{
    use OnBridgeConnection;

    /** @var list<string> */
    protected $fillable = [
        'tokenable_type',
        'tokenable_id',
        'name',
        'token',
        'scopes',
        'client',
        'expires_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Read through an accessor so a table without the column, in an
     * application that published the migrations before binding existed,
     * reads as unbound rather than throwing under strict attribute access.
     *
     * @return Attribute<string|null, never>
     */
    protected function binding(): Attribute
    {
        return Attribute::get(fn (mixed $value): ?string => is_scalar($value) && $value !== '' ? (string) $value : null);
    }

    protected function bridgeTable(): string
    {
        return 'tokens';
    }

    /** @return MorphTo<Model, $this> */
    public function tokenable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Issue a token for a user. The plain text is returned with the record
     * and never kept. Scopes have no default: a forgotten argument must not
     * mint a token that can do everything.
     *
     * With a `ResolvesTenant` bound, the token is bound to the tenant the
     * current request belongs to. `$binding` names another one, for a
     * console command, where there is no request to ask; a screen never
     * passes it, so nobody binds a token to a tenant by typing its key.
     *
     * @param  list<string>  $scopes
     *
     * @throws TokenCannotBeBound when the token could never authenticate
     */
    public static function issue(
        Model $tokenable,
        string $name,
        array $scopes,
        ?DateTimeInterface $expiresAt = null,
        ?string $client = null,
        int|string|null $binding = null,
    ): NewMcpToken {
        $binding = self::bindingFor($binding);
        $plain = config()->string('mcp-bridge.tokens.prefix', 'mcpb_').Str::random(40);

        $token = new self;
        $token->fill([
            'tokenable_type' => $tokenable->getMorphClass(),
            'tokenable_id' => $tokenable->getKey(),
            'name' => $name,
            'token' => hash('sha256', $plain),
            'scopes' => $scopes,
            'client' => $client,
            'expires_at' => self::capped($expiresAt),
        ]);

        // Never fillable: a binding taken from input would let a caller
        // choose the tenant their token works in. Only written when there is
        // one, so an application that has not run the migration adding the
        // column still issues tokens while binding is off.
        if ($binding !== null) {
            $token->forceFill(['binding' => $binding]);
        }

        $token->save();

        return new NewMcpToken($token, $plain);
    }

    /**
     * The binding a new token gets: none while binding is off, and otherwise
     * the tenant asked for or the current one. A token with no tenant, or
     * with one while binding is off, is refused by the guard everywhere, so
     * it is refused here instead of being handed out.
     */
    protected static function bindingFor(int|string|null $asked): ?string
    {
        if (! app()->bound(ResolvesTenant::class)) {
            return $asked === null ? null : throw TokenCannotBeBound::bindingOff();
        }

        $binding = $asked ?? app(ResolvesTenant::class)->current();

        // A string either way: a key read back from the column is one, and
        // strict comparison would otherwise tell 7 from "7".
        return $binding === null || $binding === '' ? throw TokenCannotBeBound::noTenant() : (string) $binding;
    }

    /**
     * The expiry `tokens.max_lifetime` allows. Applied here, where every token
     * is made, so the panel, the Filament page, the command and an
     * application's own screen cannot each forget it: a token asked for with
     * no expiry, or a later one, gets the cap.
     */
    public static function capped(?DateTimeInterface $expiresAt): ?DateTimeInterface
    {
        $setting = config('mcp-bridge.tokens.max_lifetime');
        $max = Duration::seconds($setting, -1);

        // A cap written as `3mo` or `1w` is still a cap someone meant to
        // set. Reading it as none would issue tokens that never expire.
        if ($max < 0 && $setting !== null && $setting !== '') {
            throw new InvalidArgumentException(sprintf(
                'tokens.max_lifetime [%s] is not a duration. Write it as seconds or with s, m, h or d, such as 90d.',
                is_scalar($setting) ? (string) $setting : get_debug_type($setting),
            ));
        }

        if ($max <= 0) {
            return $expiresAt;
        }

        $cap = Date::now()->addSeconds($max);

        return $expiresAt === null || $expiresAt > $cap ? $cap : $expiresAt;
    }

    /** The one row a presented token could be, or none. */
    public static function findByPlainText(string $plain): ?self
    {
        return self::query()->where('token', hash('sha256', $plain))->first();
    }

    /**
     * Not revoked and not expired: the tokens a guard would still accept.
     *
     * @param  Builder<self>  $query
     */
    #[Scope]
    protected function usable(Builder $query): void
    {
        $query->whereNull('revoked_at')
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ! $this->hasExpired();
    }

    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * Whether this token carries a scope.
     *
     * Only `*` holds everything, and a token issued with no scopes holds
     * nothing, the honest reading for a credential: an empty list used to be
     * the wildcard, so a token created
     * without thinking about scopes was a token that could do anything.
     */
    public function can(string $scope): bool
    {
        if (! $this->isUsable()) {
            return false;
        }

        foreach ($this->scopes as $granted) {
            if ($granted === $scope || Str::is($granted, $scope)) {
                return true;
            }
        }

        return false;
    }

    public function holdsEveryScope(): bool
    {
        return in_array('*', $this->scopes, true);
    }

    /**
     * Once a minute at most. A client lists tools and calls one in quick
     * succession, and a row written on every request is a write the trail
     * does not need, since "last used" is not "every use".
     */
    public function markUsed(): void
    {
        if ($this->last_used_at !== null && $this->last_used_at->gt(Date::now()->subMinute())) {
            return;
        }

        $this->forceFill(['last_used_at' => Date::now()])->saveQuietly();
    }

    public function revoke(): void
    {
        $this->forceFill(['revoked_at' => Date::now()])->save();
    }
}
