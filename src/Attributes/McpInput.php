<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Attributes;

use Attribute;

/**
 * Name the FormRequest or data object whose rules describe this tool's input:
 * for a route action that validates inline or type-hints a plain Request, a
 * model's writes, or an action shaped `handle(Model $record, array $data)`,
 * whose one array parameter receives the validated input. Read by
 * `SchemaBuilder`, `ModelSchema`, `ActionSource` and `ActionExecutor`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class McpInput
{
    /** @param class-string $request */
    public function __construct(public string $request) {}
}
