<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\LedgerResource\ListLedger;

/**
 * Orders shown only as rows of a table, with no page of their own, so the
 * table's per-person scope is the only thing that decides who sees one.
 */
class LedgerResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $slug = 'ledger';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(50),
            TextInput::make('user_id')->numeric(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('title')])
            ->modifyQueryUsing(fn (Builder $query): Builder => auth()->user()?->getAttribute('is_admin') ? $query : $query->where('user_id', auth()->id()));
    }

    public static function getPages(): array
    {
        return ['index' => ListLedger::route('/')];
    }
}
