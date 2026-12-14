<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Laravel\Passport\HasApiTokens;

/** A user signed in through Passport, needing no database behind it. */
class PassportAgentUser extends TestUser
{
    use HasApiTokens;
}
