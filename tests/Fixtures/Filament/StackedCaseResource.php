<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Resources\Resource;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\StackedCaseResource\ListStackedCases;

/**
 * Tickets laid out in a stack, where the panel asks each record what it
 * shows, with no infolist and no page of their own, so `get` answers with
 * the row as well.
 */
class StackedCaseResource extends Resource
{
    protected static ?string $model = Ticket::class;

    protected static ?string $slug = 'stacked-cases';

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title'),
            Stack::make([
                TextColumn::make('notes'),
                TextColumn::make('internal_code')->visible(fn (): bool => CaseResource::lead()),
            ])->visible(fn (?Ticket $record): bool => $record?->getAttribute('status') === 'open'),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListStackedCases::route('/')];
    }
}
