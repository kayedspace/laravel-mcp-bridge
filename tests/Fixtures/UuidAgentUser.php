<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User;
use KayedSpace\McpBridge\Concerns\HasMcpTokens;

/** A user keyed by UUID, as many applications on PostgreSQL are. */
class UuidAgentUser extends User
{
    use HasMcpTokens;
    use HasUuids;

    protected $table = 'uuid_users';

    protected $guarded = [];
}
