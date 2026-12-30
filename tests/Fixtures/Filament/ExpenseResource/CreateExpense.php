<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;

use Filament\Resources\Pages\CreateRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;

class CreateExpense extends CreateRecord
{
    protected static string $resource = ExpenseResource::class;

    /** The panel is registered without its routes. */
    protected function getRedirectUrl(): string
    {
        return '/desk/expenses';
    }
}
