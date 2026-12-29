<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource;

class ListCases extends ListRecords
{
    protected static string $resource = CaseResource::class;
}
