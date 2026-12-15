<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\LedgerResource;

use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\LedgerResource;

class ListLedger extends ListRecords
{
    protected static string $resource = LedgerResource::class;

    /** A modal create: the resource has no create page to link to. */
    protected function getHeaderActions(): array
    {
        return [CreateAction::make()];
    }
}
