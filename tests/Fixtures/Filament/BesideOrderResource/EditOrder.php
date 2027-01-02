<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;

use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Attributes\McpRateLimit;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\EditOrder as Shown;

/** Its own form, and a button of its header by its whole entry. Nothing reads a rate limit of the page itself. */
#[McpRateLimit(5)]
#[McpAction(['save', 'edit:publish'], scopes: ['orders:write'], abilities: ['change-orders'])]
class EditOrder extends Shown
{
    protected static string $resource = BesideOrderResource::class;
}
