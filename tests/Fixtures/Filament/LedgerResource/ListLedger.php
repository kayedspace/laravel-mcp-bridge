<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\LedgerResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\LedgerResource;

class ListLedger extends ListRecords
{
    protected static string $resource = LedgerResource::class;
}
