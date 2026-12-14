<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    /** The page narrows its own table, which the resource's query knows nothing of. */
    protected function getTableQuery(): Builder
    {
        return parent::getTableQuery()->where('title', '!=', 'Private');
    }
}
