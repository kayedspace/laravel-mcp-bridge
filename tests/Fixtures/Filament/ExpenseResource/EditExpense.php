<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;

use Filament\Resources\Pages\EditRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;

class EditExpense extends EditRecord
{
    protected static string $resource = ExpenseResource::class;

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return ExpenseResource::$fill === null ? $data : (ExpenseResource::$fill)($data);
    }

    protected function getHeaderActions(): array
    {
        return ExpenseResource::$actions === null ? [] : (ExpenseResource::$actions)();
    }
}
