<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Models;

use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantScope;

/**
 * A tenant-owned record an operations server manages. Its policy is
 * registered by the test that serves it, so the suites that discover every
 * fixture model find this one refused rather than listed.
 */
#[McpTool]
#[McpScope('ops:read')]
#[McpAbility('view records')]
#[ScopedBy(TenantScope::class)]
class TenantRecord extends Model
{
    protected $table = 'tenant_records';

    protected $guarded = [];
}
