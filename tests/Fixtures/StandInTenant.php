<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Closure;
use KayedSpace\McpBridge\Contracts\ProvidesSchemaContext;

/** What an application puts in schema.context: a tenant for the reading, ended after it. */
final class StandInTenant implements ProvidesSchemaContext
{
    public static int $calls = 0;

    public function __invoke(Closure $read): mixed
    {
        self::$calls++;
        $previous = RulesTenant::$current;
        RulesTenant::$current = 'stand-in';

        try {
            return $read();
        } finally {
            RulesTenant::$current = $previous;
        }
    }
}
