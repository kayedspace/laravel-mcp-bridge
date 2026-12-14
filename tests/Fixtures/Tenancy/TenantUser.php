<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Tenancy;

use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Foundation\Auth\User as Authenticatable;
use KayedSpace\McpBridge\Concerns\HasMcpTokens;

/**
 * One user model for every audience, scoped to its tenant, the way a
 * host-tenanted application keeps its accounts. `permissions` stands in for
 * spatie/laravel-permission's checkPermissionTo().
 *
 * @property int $id
 * @property string $tenant_id
 * @property bool $is_admin
 * @property list<string> $permissions
 */
#[ScopedBy(TenantScope::class)]
class TenantUser extends Authenticatable
{
    use HasMcpTokens;

    protected $table = 'tenant_users';

    protected $guarded = [];

    protected $casts = ['is_admin' => 'boolean', 'permissions' => 'array'];

    public function checkPermissionTo(string $permission, ?string $guard = null): bool
    {
        // Spatie answers false for a permission in another guard.
        if ($guard !== null && $guard !== 'web') {
            return false;
        }

        return in_array($permission, $this->permissions ?? [], true);
    }
}
