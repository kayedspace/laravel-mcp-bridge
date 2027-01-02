<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;

use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ListOrders as Shown;

/** A button of its header, and one of its table. */
#[McpAction('archiveDrafts', scopes: ['orders:write'], abilities: ['change-orders'])]
#[McpAction('table:rename', scopes: ['orders:write'], abilities: ['change-orders'], confirm: true)]
class ListOrders extends Shown
{
    protected static string $resource = BesideOrderResource::class;
}
