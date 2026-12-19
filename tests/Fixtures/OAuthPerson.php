<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use KayedSpace\McpBridge\Concerns\HasMcpTokens;
use Laravel\Passport\HasApiTokens;

/** A person on the `users` table who connects agents through Passport and holds package tokens too. */
class OAuthPerson extends User
{
    use HasApiTokens;
    use HasMcpTokens;

    protected $table = 'users';

    protected $guarded = [];
}
