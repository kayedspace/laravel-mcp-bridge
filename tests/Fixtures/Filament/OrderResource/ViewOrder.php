<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('flag')
                ->action(fn (Order $record) => $record->update(['status' => 'flagged'])),
        ];
    }
}
