<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TicketResource\ListAliasedTickets;

/** Tickets whose table sorts, searches and filters by other columns than the names it shows say. */
class AliasedTicketResource extends TicketResource
{
    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->sortable(['notes'])->searchable(['notes']),
                TextColumn::make('author.name')->sortable(['email']),
                TextColumn::make('created_at')->sortable(),
            ])
            ->filters([
                SelectFilter::make('state')->options(['open' => 'Open'])->attribute('tickets.status'),
                SelectFilter::make('city')->options(['cairo' => 'Cairo'])->attribute('tickets.notes->place->city'),
                TrashedFilter::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListAliasedTickets::route('/')];
    }
}
