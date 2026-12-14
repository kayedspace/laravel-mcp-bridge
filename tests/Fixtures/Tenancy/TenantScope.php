<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Tenancy;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** The rule stancl's TenantScope follows: filter only while a tenant is initialised. */
final class TenantScope implements Scope
{
    /** @param Builder<Model> $builder */
    public function apply(Builder $builder, Model $model): void
    {
        if (Tenancy::$current === null) {
            return;
        }

        $builder->where($model->qualifyColumn('tenant_id'), Tenancy::$current);
    }
}
