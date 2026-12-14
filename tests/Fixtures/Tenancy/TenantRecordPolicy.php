<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Tenancy;

use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Models\TenantRecord;

final class TenantRecordPolicy
{
    public function viewAny(TenantUser $user): bool
    {
        return $user->is_admin;
    }

    public function view(TenantUser $user, TenantRecord $record): bool
    {
        return $user->is_admin;
    }
}
