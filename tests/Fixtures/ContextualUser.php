<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use RuntimeException;

/** A user model that cannot be built outside the context it needs, such as a tenant. */
class ContextualUser extends User
{
    /** @param  array<string, mixed>  $attributes */
    public function __construct(array $attributes = [])
    {
        throw new RuntimeException('Built only inside a tenant.');
    }
}
