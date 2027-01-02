<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;

use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ManageOrderNotes as Shown;

/** A button of its header, and one of its table. */
#[McpAction('stamp', scopes: ['orders:write'], abilities: ['change-orders'])]
#[McpAction('table:pin', scopes: ['orders:write'], abilities: ['change-orders'])]
class ManageOrderNotes extends Shown
{
    protected static string $resource = BesideOrderResource::class;
}
