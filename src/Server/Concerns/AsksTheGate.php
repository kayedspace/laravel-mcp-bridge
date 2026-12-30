<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Server\Concerns;

use KayedSpace\McpBridge\Security\ActorResolver;
use KayedSpace\McpBridge\Security\ScopeGate;
use KayedSpace\McpBridge\Server\ServerKeyResolver;
use Laravel\Mcp\Request;

/**
 * For a tool the server adds itself. It is in no manifest, so nothing puts
 * it through the gate, and it asks what the gate asks of every compiled tool
 * first: whether it is switched off, and whether the account may use the
 * server at all. Asked when listing, and by the tool again when called.
 *
 * @property ActorResolver $actors
 * @property ScopeGate $gate
 * @property ServerKeyResolver $keys
 */
trait AsksTheGate
{
    /** What the kill switch and the audit trail call the kind of tool this is. */
    abstract protected function source(): string;

    public function shouldRegister(Request $request): bool
    {
        return $this->gate->turnedAway($this->name(), $this->source(), $this->keys->current(), $this->actors->resolve($request->user())) === null;
    }
}
