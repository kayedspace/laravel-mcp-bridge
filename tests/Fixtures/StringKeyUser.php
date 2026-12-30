<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Foundation\Auth\User;
use KayedSpace\McpBridge\Concerns\HasMcpTokens;

/** A user whose key is text the application chooses, such as a staff number, with no trait that says so. */
class StringKeyUser extends User
{
    use HasMcpTokens;

    protected $table = 'string_key_users';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $guarded = [];
}
