<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Actions\Action;
use Filament\Resources\Pages\ViewRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;
use RuntimeException;

class ViewOrder extends ViewRecord
{
    protected static string $resource = OrderResource::class;

    /** Set by a test, for header actions only a request can build. */
    public static bool $actionsNeedRequest = false;

    protected function getHeaderActions(): array
    {
        if (static::$actionsNeedRequest) {
            throw new RuntimeException('No one is signed in.');
        }

        return [
            Action::make('flag')
                ->action(fn (Order $record) => $record->update(['status' => 'flagged'])),
            // Named like a route verb, and still its own tool.
            Action::make('show')
                ->action(fn (Order $record) => $record->update(['status' => 'shown'])),
        ];
    }
}
