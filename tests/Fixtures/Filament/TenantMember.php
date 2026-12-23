<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Illuminate\Database\Eloquent\Model;

/**
 * Someone a panel with tenancy lets into one tenant only: the account that
 * is their own, an account being the tenant its orders belong to.
 */
class TenantMember extends PanelUser implements HasTenants
{
    public function canAccessTenant(Model $tenant): bool
    {
        return $tenant->is($this);
    }

    /** @return list<Model> */
    public function getTenants(Panel $panel): array
    {
        return [$this];
    }
}
