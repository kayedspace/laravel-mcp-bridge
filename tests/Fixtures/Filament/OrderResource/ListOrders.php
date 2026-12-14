<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;
}
