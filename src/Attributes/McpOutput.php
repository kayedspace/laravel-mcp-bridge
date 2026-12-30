<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Attributes;

use Attribute;

/**
 * Shape and trim what the agent receives. The record's types come from
 * `integrations.scramble.responses`, not from here.
 *
 * `withhold` is the attribute form of `routes.<name>.withhold`: keys removed
 * from the answer wherever they appear, matched as `security.withhold`
 * matches. Read for route tools.
 *
 * On a Filament resource, `withhold` is its entry's `withhold`: fields, by
 * dotted path, that its list and get never read, and on a relation manager
 * those the list of what it shows never reads. Nothing else is read there.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class McpOutput
{
    /**
     * @param  list<string>  $fields  keep only these keys of each record
     * @param  list<string>  $withhold  remove these keys at every depth, `customer.address` inside `customer` alone
     */
    public function __construct(
        public array $fields = [],
        public ?int $maxItems = null,
        public array $withhold = [],
    ) {}
}
