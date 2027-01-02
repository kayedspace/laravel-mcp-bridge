<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;

use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\CreateOrder as Shown;

/** Its own form. */
#[McpAction('create', scopes: ['orders:write'], abilities: ['change-orders'], withholdInput: ['status'])]
class CreateOrder extends Shown
{
    protected static string $resource = BesideOrderResource::class;
}
