<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\StackedCaseResource;

use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\StackedCaseResource;

class ListStackedCases extends ListRecords
{
    protected static string $resource = StackedCaseResource::class;

    public function table(Table $table): Table
    {
        return $table->pushColumns([TextColumn::make('archived')]);
    }
}
