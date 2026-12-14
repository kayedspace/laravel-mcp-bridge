<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Actions;

use Illuminate\Support\Facades\Auth;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Models\TenantRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Tenancy\Tenancy;

/**
 * Reports what an operations action sees while it runs: the tenant, the
 * records the tenant scope lets through, the actor, and the user an auditing
 * package resolves from the default guard.
 */
#[McpTool(description: 'List the records of this tenant.')]
#[McpScope('ops:read')]
#[McpAbility('view records')]
class ListTenantRecords
{
    /** @return array<string, mixed> */
    public function handle(): array
    {
        $guard = config('auth.defaults.guard');

        return [
            'tenant' => Tenancy::$current ?? 'none',
            'titles' => TenantRecord::query()->orderBy('title')->pluck('title')->all(),
            'actor' => Auth::id(),
            'default_guard' => $guard,
            'audit_user' => Auth::guard(is_string($guard) ? $guard : null)->user()?->getAuthIdentifier(),
        ];
    }
}
