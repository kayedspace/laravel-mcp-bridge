<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\StaffOrderResource;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\StaffOrderResource;

class ListStaffOrders extends ListRecords
{
    protected static string $resource = StaffOrderResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
