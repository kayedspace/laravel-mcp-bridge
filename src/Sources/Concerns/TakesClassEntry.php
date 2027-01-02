<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Sources\Concerns;

use KayedSpace\McpBridge\Contracts\Source;
use KayedSpace\McpBridge\Data\Declared;

/**
 * The entry a command, a job, an action or a model has under
 * `mcp-bridge.classes`, keyed by its class: what `routes` is to a route, for
 * the sources an attribute alone opts in. So it holds a tool back and never
 * serves one: it excludes, asks for a confirmation, or sets the rate limit.
 *
 * @phpstan-require-implements Source
 */
trait TakesClassEntry
{
    /** @return array<array-key, mixed> */
    protected function entry(string $class): array
    {
        $entry = $this->config->array('mcp-bridge.classes', [])[$class] ?? null;

        return is_array($entry) ? $entry : [];
    }

    /** @param array<array-key, mixed> $entry */
    protected function declared(Declared $declared, array $entry): Declared
    {
        $limit = $entry['rate_limit'] ?? null;

        return Declared::fromArray([
            ...$declared->withConfirm($entry['confirm'] ?? null)->toArray(),
            'rate_limit' => match (true) {
                $limit === null || $limit === '' => $declared->rateLimit,
                // Not a rate, so the tool is refused rather than served with none.
                ! is_string($limit) => is_scalar($limit) ? (string) $limit : get_debug_type($limit),
                default => $limit,
            },
        ]);
    }
}
