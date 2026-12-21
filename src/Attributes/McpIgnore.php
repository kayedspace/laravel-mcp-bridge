<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Attributes;

use Attribute;

/**
 * Exclude from discovery in any mode. Wins over every opt-in. On a Filament
 * resource it is its `resources` entry's `exclude`.
 */
#[Attribute(Attribute::TARGET_CLASS | Attribute::TARGET_METHOD)]
final readonly class McpIgnore {}
