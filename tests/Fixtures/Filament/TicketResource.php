<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Stack;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TicketResource\ListTickets;

/**
 * A resource whose query hides archived tickets, with the column and entry
 * shapes the source has to tell apart: plain, related, hidden outright,
 * hidden by a closure or with its layout, computed by a closure, an
 * aggregate, a relation itself, and entries under another record.
 */
class TicketResource extends Resource
{
    protected static ?string $model = Ticket::class;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('archived', false);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->searchable(),
            TextColumn::make('status'),
            TextColumn::make('author.name'),
            TextColumn::make('secret'),
            TextColumn::make('notes')->hidden(),
            TextColumn::make('internal_code')->visible(fn (): bool => true),
            TextColumn::make('summary')->state(fn (Ticket $record): string => "#{$record->id}"),
            TextColumn::make('created_at')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('replies_count')->counts('replies'),
            ImageColumn::make('photo'),
            Stack::make([TextColumn::make('internal_note')])->visible(fn (): bool => true),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Ticket')->schema([
                TextEntry::make('title'),
                TextEntry::make('notes'),
                TextEntry::make('author.name'),
                TextEntry::make('author'),
                TextEntry::make('internal_code')->hidden(fn (): bool => false),
                TextEntry::make('reply_summary')->state(fn (Ticket $record): string => 'replies'),
                ImageEntry::make('photo'),
            ]),
            Group::make()->relationship('author')->schema([
                TextEntry::make('email'),
            ]),
            Group::make()->statePath('meta')->schema([
                TextEntry::make('channel'),
            ]),
            RepeatableEntry::make('replies')->schema([
                TextEntry::make('body'),
            ]),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTickets::route('/'),
        ];
    }
}
