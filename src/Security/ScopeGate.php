<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Security;

use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use KayedSpace\McpBridge\Contracts\AuthorizesTools;
use KayedSpace\McpBridge\Data\FilamentActionTarget;
use KayedSpace\McpBridge\Data\FilamentRelationTarget;
use KayedSpace\McpBridge\Data\FilamentTarget;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Execution\FilamentExecutor;

/**
 * Everything that must hold before a tool runs: token scopes, Gate abilities,
 * the per-tool rate limit, and confirmation for destructive work.
 *
 * Scopes and abilities are checked twice, once when listing so the tool is
 * hidden and once here, because hiding a tool is not enforcement.
 */
class ScopeGate implements AuthorizesTools
{
    /**
     * The gate an application defines to decide who may use its MCP servers
     * at all, such as only subscribers. Undefined, it decides nothing, so a
     * fresh install keeps working; defined, it is asked on every listing and
     * every call, with the server's key as its argument.
     */
    public const ACCESS = 'accessMcp';

    public function __construct(
        protected TokenScopes $scopes,
        protected Gate $gate,
        protected RateLimiter $limiter,
        protected ConfirmationHandles $handles,
        protected KillSwitch $kill,
    ) {}

    public function visible(ToolDefinition $definition, ?Authenticatable $actor): bool
    {
        return $this->turnedAway($definition->name, $definition->source, $definition->server, $actor) === null
            && $this->missingScope($definition, $actor, listing: true) === null
            && $this->deniedAbility($definition, $actor, listing: true) === null
            && ! $this->barredFromPanel($definition, $actor);
    }

    public function check(ToolCall $call): ?ToolResult
    {
        $definition = $call->definition;
        $actor = $call->actor;

        $turnedAway = $this->turnedAway($definition->name, $definition->source, $definition->server, $actor);

        if ($turnedAway !== null) {
            return $turnedAway;
        }

        $scope = $this->missingScope($definition, $actor);

        if ($scope !== null) {
            return ToolResult::error('MCP_BRIDGE_SCOPE', $scope);
        }

        $ability = $this->deniedAbility($definition, $actor);

        if ($ability !== null) {
            return ToolResult::error('MCP_BRIDGE_FORBIDDEN', $ability);
        }

        // The compiler refuses such a tool, so only a manifest built before
        // it did can carry one. Refused rather than run, because an unread
        // limit is no limit, and nobody wrote one meaning that.
        if ($definition->limits->rateLimitIsInvalid()) {
            return ToolResult::error(
                'MCP_BRIDGE_INVALID_RATE_LIMIT',
                "The tool [{$definition->name}] has a rate limit that cannot be read. Do not retry.",
            );
        }

        if (($seconds = $this->rateLimited($call)) !== null) {
            return ToolResult::error(
                'MCP_BRIDGE_RATE_LIMITED',
                "This tool is rate limited. Retry after {$seconds} seconds.",
            );
        }

        return $this->confirmation($call);
    }

    /**
     * What is asked before anything about the tool itself, and so of one
     * with no definition too: whether it is switched off, and whether the
     * application lets this account use the server at all.
     */
    public function turnedAway(string $tool, string $source, string $server, ?Authenticatable $actor): ?ToolResult
    {
        // A client that cached a tool list a minute ago must not be able to
        // call something that has since been switched off.
        if ($this->kill->isOff($tool, $source, $server)) {
            return ToolResult::error('MCP_BRIDGE_DISABLED', "The tool [{$tool}] is switched off. Do not retry.");
        }

        if ($this->gate->has(self::ACCESS) && $this->gate->forUser($actor)->denies(self::ACCESS, [$server])) {
            return ToolResult::error('MCP_BRIDGE_ACCESS', 'This account does not have access to these tools. Do not retry.');
        }

        return null;
    }

    /**
     * Confirmation is a two-step handshake, not an error: the first call
     * returns what would happen plus a handle, and the agent calls again with
     * it once the user has agreed.
     */
    protected function confirmation(ToolCall $call): ?ToolResult
    {
        // Asking which choices a field offers, or what the form holds, runs
        // nothing, as opening the modal in the panel asks no one to confirm.
        if (! $call->definition->authority->confirm || $call->onlyAsks()) {
            return null;
        }

        if ($this->handles->redeem($call)) {
            return null;
        }

        if ($call->confirm !== null && $call->confirm !== '') {
            return ToolResult::error(
                'MCP_BRIDGE_CONFIRMATION_EXPIRED',
                'That confirmation is no longer valid, because it was already used, it expired, '.
                'or the arguments changed. Call the tool again without it to get a fresh preview.',
            );
        }

        $handle = $this->handles->issue($call);

        return new ToolResult(
            text: $this->preview($call, $handle),
            structured: [
                'confirmation' => [
                    'required' => true,
                    'handle' => $handle,
                    'expires_in' => $this->handles->ttl(),
                ],
            ],
            isError: false,
            errorCode: 'MCP_BRIDGE_CONFIRMATION_REQUIRED',
        );
    }

    /**
     * The handle is in the text as well as the structured content, because a
     * client that reads only text would otherwise be told to send back
     * something it was never shown.
     */
    protected function preview(ToolCall $call, string $handle): string
    {
        $definition = $call->definition;

        $message = $definition->authority->confirmMessage
            ?? 'This will run ['.$definition->name.'] on '.$definition->target->describe().'.';

        $arguments = $call->arguments === []
            ? 'no arguments'
            : (string) json_encode($call->arguments);

        return $message.' Arguments: '.$arguments.'. '
            .'Ask the user to confirm, then call this tool again with this value as the [confirm] argument: '
            .$handle;
    }

    /**
     * A Filament tool is listed only for someone its panel lets in. Asked
     * of the Gate like an ability, but of every Filament tool and never
     * written in its authority, because the panel's door is the panel's and
     * no entry can open it. Only when listing: a call meets the same door
     * where the tool runs. Without the ability, Filament is not installed
     * and the tool could not run for anyone.
     */
    protected function barredFromPanel(ToolDefinition $definition, ?Authenticatable $actor): bool
    {
        $target = $definition->target;

        return ($target instanceof FilamentTarget || $target instanceof FilamentActionTarget || $target instanceof FilamentRelationTarget)
            && ! $this->gate->forUser($actor)->allows(FilamentExecutor::ENTER, [$target->resource, $target->panel]);
    }

    protected function missingScope(ToolDefinition $definition, ?Authenticatable $actor, bool $listing = false): ?string
    {
        return $this->scopes->refusalFor($definition->authority->scopes, $actor, 'tool', $definition->server, $listing);
    }

    protected function deniedAbility(ToolDefinition $definition, ?Authenticatable $actor, bool $listing = false): ?string
    {
        $target = $definition->target;
        $panel = $target instanceof FilamentTarget || $target instanceof FilamentActionTarget || $target instanceof FilamentRelationTarget ? [$target->panel, $listing] : [];

        foreach ($definition->authority->abilities as $ability) {
            // A resource asked to answer for itself is asked inside the
            // panel this tool is served through, which the ability as
            // written cannot name: only class names follow its comma. A list
            // may find that panel's door as the tool before found it, and a
            // call never does.
            // An ability somebody wrote about another resource is asked
            // where that resource is, as it always was.
            [$name, $about] = [...explode(',', $ability, 2), null];
            $asksResource = in_array($name, [FilamentExecutor::ACCESS, FilamentExecutor::CREATE], true) && $about === ($target->resource ?? null);

            if (! self::allows($this->gate, $actor, $ability, $asksResource ? $panel : [])) {
                return "Not allowed: this tool requires the [{$ability}] ability. Do not retry.";
            }
        }

        return null;
    }

    /**
     * An ability as the `can:` middleware writes one: `viewAny,App\Models\Order`
     * asks the Order policy's viewAny. No route binds a model to a tool, so
     * only class names may follow the comma, and anything else denies.
     *
     * @param  list<string|bool>  $context  what the gate itself adds after them, never read from the ability
     */
    public static function allows(Gate $gate, ?Authenticatable $actor, string $ability, array $context = []): bool
    {
        $arguments = array_map('trim', explode(',', $ability));
        $name = array_shift($arguments);

        foreach ($arguments as $argument) {
            if (! class_exists($argument)) {
                return false;
            }
        }

        return $gate->forUser($actor)->allows($name, [...$arguments, ...$context]);
    }

    /** @return int|null seconds to wait, or null when the call may proceed */
    protected function rateLimited(ToolCall $call): ?int
    {
        $limit = $call->definition->limits->rate();

        if ($limit === null) {
            return null;
        }

        $identifier = $call->actor->getAuthIdentifier();
        // The actor's class beside its id, so two user models sharing an id
        // do not share one allowance.
        $key = 'mcp-bridge:'.$call->definition->name.':'.$call->actor::class.':'.(is_scalar($identifier) ? $identifier : 'unknown');

        if ($this->limiter->tooManyAttempts($key, $limit->maxAttempts)) {
            return $this->limiter->availableIn($key);
        }

        $this->limiter->hit($key, $limit->decaySeconds);

        return null;
    }
}
