<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * A tenancy package in miniature: `current()` is null until a tenant is
 * started, the way stancl/tenancy's `tenant()` is, so a rule that calls it
 * outside a tenant fails.
 */
final class RulesTenant
{
    public static ?string $current = null;

    public function __construct(public readonly string $key) {}

    public static function current(): ?self
    {
        return self::$current === null ? null : new self(self::$current);
    }

    /** An exists rule narrowed to this tenant. */
    public function exists(string $table, string $column): Exists
    {
        return Rule::exists($table, $column)->where('tenant_id', $this->key);
    }
}
