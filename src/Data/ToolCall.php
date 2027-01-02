<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Data;

use Illuminate\Contracts\Auth\Authenticatable;
use KayedSpace\McpBridge\Support\Paths;

/**
 * One call in flight. The actor is never null: a tool that cannot resolve a
 * real user does not run.
 */
final readonly class ToolCall
{
    /** The input a tool offers when a field's choices depend on the answers before it. */
    public const OPTIONS_FOR = 'options_for';

    public const SEARCH = 'search';

    /** The input that asks what the form holds, where reading it is switched on. */
    public const READ_FORM = 'read_form';

    /** @param array<string, mixed> $arguments */
    public function __construct(
        public ToolDefinition $definition,
        public array $arguments,
        public Authenticatable $actor,
        public string $requestId,
        public ?string $clientName = null,
        public ?string $confirm = null,
        public ?string $idempotencyKey = null,
    ) {}

    public function argument(string $key, mixed $default = null): mixed
    {
        return data_get($this->arguments, $key, $default);
    }

    /**
     * Whether the call asks about the form rather than running the tool. It
     * runs nothing, so it is neither confirmed nor answered from an
     * idempotency key; every other check holds.
     */
    public function onlyAsks(): bool
    {
        return $this->asksOptions() || $this->asksForm();
    }

    /** Whether the call asks which choices a field offers. */
    public function asksOptions(): bool
    {
        // Any value at all, so a malformed one is refused, never run.
        return ($this->arguments[self::OPTIONS_FOR] ?? null) !== null
            && in_array('options', $this->definition->input->get(self::OPTIONS_FOR)->origin ?? [], true);
    }

    /** Whether the call asks what the form holds. */
    public function asksForm(): bool
    {
        // Anything but a no, so a malformed yes never runs the tool.
        return ! in_array($this->arguments[self::READ_FORM] ?? null, [null, false], true)
            && in_array('filament:read_form', $this->definition->input->get(self::READ_FORM)->origin ?? [], true);
    }

    /**
     * What a field the application fills from the authenticated user is
     * filled with.
     *
     * Hiding `user_id` from the agent only works if something then sets it.
     * A route's controller does, which is why hiding was enough there; a
     * model write has no controller, so the field was hidden from the agent
     * and set by nobody, and a non-nullable column made the tool a
     * guaranteed failure.
     */
    public function filledFromActor(): int|string|null
    {
        $identifier = $this->actor->getAuthIdentifier();

        return is_int($identifier) || is_string($identifier) ? $identifier : null;
    }

    /**
     * The arguments the agent was entitled to send.
     *
     * A hidden field is not the agent's to set, and keeping it out of the
     * advertised schema is the courtesy rather than the enforcement: an agent
     * that sends `user_id` anyway, because it guessed or because it read the
     * REST documentation, must not have it forwarded. Every executor that
     * takes the agent's arguments takes these instead, and a group or a list
     * is read from them too: what is hidden inside one travels with it.
     *
     * @param  bool  $fills  whether a field filled from the actor is, which only a call that makes a record wants; left out otherwise
     * @return array<string, mixed>
     */
    public function visibleArguments(bool $fills = true): array
    {
        $arguments = $this->arguments;

        foreach ($this->definition->input->fields as $path => $field) {
            if (! $field->hidden) {
                continue;
            }

            // A field filled from the actor is handed over as the actor's
            // value, whatever the agent sent; every other hidden field is
            // simply not the agent's.
            $value = $fills && $field->filledFrom === 'auth' ? $this->filledFromActor() : null;
            $arguments = $value === null ? Paths::forget($arguments, $path) : Paths::set($arguments, $path, $value);
        }

        /** @var array<string, mixed> $arguments */
        return $arguments;
    }
}
