<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Exceptions;

use RuntimeException;

/**
 * A token that would be refused everywhere, so it is not issued at all.
 *
 * Its own class so the screens that issue tokens can tell this refusal,
 * which the person issuing can act on, from a failure they cannot.
 */
class TokenCannotBeBound extends RuntimeException
{
    public static function noTenant(): self
    {
        return new self(
            'This request identifies no tenant, so a token issued here could never authenticate. '.
            'Issue it from inside a tenant, or pass the tenant to bind it to.',
        );
    }

    public static function bindingOff(): self
    {
        return new self(
            'Token binding is off, because nothing is bound to KayedSpace\McpBridge\Contracts\ResolvesTenant, '.
            'so a token with a binding would be refused everywhere.',
        );
    }
}
