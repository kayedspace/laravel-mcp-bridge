<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;

class ListExpenses extends ListRecords
{
    protected static string $resource = ExpenseResource::class;
}
