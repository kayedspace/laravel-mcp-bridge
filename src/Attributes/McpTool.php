<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Attributes;

use Attribute;

/**
 * Opt something in as a tool, and override how the agent sees it.
 *
 * On a controller class it applies to every action; on a method it overrides
 * the class. On a command, job or action class it is what opts that item in,
 * and the class is the only level there is.
 *
 * On a model, `operations` narrows `sources.model.operations` for that model
 * alone: a model that should only ever be read lists `['list', 'get']`. It
 * can only narrow, never widen, because widening a write from code would
 * lift an exposure default the configuration set, and that is the one
 * change in this package that cannot be quiet. Read by `ModelSource`.
 *
 * On a Filament resource of the source's panel it opts the resource in, as
 * listing it under `sources.filament.resources` does; its arguments are not
 * read there, since each of its tools names and describes itself. On one of
 * the resource's relation managers, or a page of it that manages related
 * records, it opts in the list of those records, as naming that table under
 * `sources.filament.relations` does. Read by `FilamentSource`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class McpTool
{
    /** @param list<string> $operations */
    public function __construct(
        public ?string $name = null,
        public ?string $title = null,
        public ?string $description = null,
        public array $operations = [],
    ) {}
}
