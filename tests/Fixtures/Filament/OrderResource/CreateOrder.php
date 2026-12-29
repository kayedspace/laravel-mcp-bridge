<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

class CreateOrder extends CreateRecord
{
    protected static string $resource = OrderResource::class;

    protected function afterCreate(): void
    {
        if ($this->getRecord()?->getAttribute('title') === 'Unsent') {
            Notification::make()->title('The customer was not told')->danger()->send();
        }
    }
}
