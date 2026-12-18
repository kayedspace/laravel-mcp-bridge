<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Attributes\ScopedBy;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\TenantScope;
use Laravel\Passport\HasApiTokens;

/**
 * A staff account keyed by UUID, scoped to its tenant, that signs in to the
 * panel and connects agents through Passport.
 *
 * @property string $id
 * @property string $tenant_id
 * @property bool $is_admin
 */
#[ScopedBy(TenantScope::class)]
class UuidStaff extends User implements FilamentUser
{
    use HasApiTokens;
    use HasUuids;

    protected $table = 'uuid_staff';

    protected $guarded = [];

    protected $casts = ['is_admin' => 'boolean'];

    public function canAccessPanel(Panel $panel): bool
    {
        return true;
    }
}
