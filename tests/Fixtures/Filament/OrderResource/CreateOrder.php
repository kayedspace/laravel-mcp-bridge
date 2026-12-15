<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Resources\Pages\CreateRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

class CreateOrder extends CreateRecord
{
    protected static string $resource = OrderResource::class;
}
