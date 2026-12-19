<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use Laravel\Passport\HasApiTokens;

/** Someone on a second user table, signed in on a guard of its own, whose ids are the same numbers as the people's. */
class OAuthStaff extends User
{
    use HasApiTokens;

    protected $table = 'staff';

    protected $guarded = [];
}
