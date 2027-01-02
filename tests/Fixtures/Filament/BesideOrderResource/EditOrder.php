<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;

use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\EditOrder as Shown;

/** Its own form, and a button of its header. */
#[McpAction(['save', 'publish'], scopes: ['orders:write'], abilities: ['change-orders'])]
class EditOrder extends Shown {}
