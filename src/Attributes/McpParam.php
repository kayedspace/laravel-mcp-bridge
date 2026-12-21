<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Attributes;

use Attribute;

/**
 * Describe, retype or hide one input field, by its dot path.
 *
 * This is the most specific layer of the schema merge, so it wins over rules,
 * route parameters and documentation attributes alike. On a route it can
 * also add a field the rules never mentioned; on every other source it
 * shapes a field the source produced.
 *
 * `fromAuth` is the per-tool form of `security.fill_from_auth`: `true` hides
 * the field and fills it from the acting user, `false` keeps a globally
 * listed name in the agent's hands for this one tool, which is what an
 * admin tool that assigns records to other users needs. Read by
 * `ManifestCompiler` for every source.
 *
 * `withhold` is the attribute form of `routes.<name>.withhold_input`: the
 * field is hidden as `hidden` hides it, and on a route tool an agent that
 * sends it anyway is refused by name rather than ignored.
 *
 * `auditMask` is the attribute form of `routes.<name>.audit_mask`: the
 * argument's value is masked in the audit trail, and only there.
 *
 * On a Filament resource only `withhold` is read: the resource entry's
 * `withhold_input`, a field none of its actions takes from an agent.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD | Attribute::IS_REPEATABLE)]
final readonly class McpParam
{
    /** @param list<string> $enum */
    public function __construct(
        public string $name,
        public ?string $description = null,
        public mixed $example = null,
        public array $enum = [],
        public ?string $type = null,
        public bool $hidden = false,
        public ?bool $fromAuth = null,
        public bool $withhold = false,
        public bool $auditMask = false,
    ) {}
}
