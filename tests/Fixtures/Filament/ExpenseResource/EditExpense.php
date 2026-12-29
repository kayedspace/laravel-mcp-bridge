<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;

use Filament\Resources\Pages\EditRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;

class EditExpense extends EditRecord
{
    protected static string $resource = ExpenseResource::class;

    protected function getHeaderActions(): array
    {
        return ExpenseResource::$actions === null ? [] : (ExpenseResource::$actions)();
    }
}
