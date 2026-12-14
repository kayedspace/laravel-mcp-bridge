<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Tenancy;

use KayedSpace\McpBridge\Contracts\ResolvesTenant;

/** What an application binds to turn token binding on: its tenancy's current key. */
final class TenantResolver implements ResolvesTenant
{
    /** Overrides the answer, for a tenancy keyed by integers. */
    public static int|string|null $answer = null;

    public function current(): int|string|null
    {
        return self::$answer ?? Tenancy::$current;
    }
}
