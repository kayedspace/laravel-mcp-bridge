<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Closure;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource\CreateExpense;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource\EditExpense;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource\ListExpenses;

/** A resource whose form and entries, and whose edit page's and table's actions, are the test's own to write. */
class ExpenseResource extends Resource
{
    protected static ?string $model = Expense::class;

    /** @var (Closure(): array<Component>)|null */
    public static ?Closure $form = null;

    /** @var (Closure(): array<Component>)|null */
    public static ?Closure $infolist = null;

    /** @var (Closure(): array<Action>)|null */
    public static ?Closure $actions = null;

    /** @var (Closure(): array<Action>)|null */
    public static ?Closure $recordActions = null;

    /** @var (Closure(array<string, mixed>): array<string, mixed>)|null what the edit page makes of the record before it fills its form */
    public static ?Closure $fill = null;

    public static function form(Schema $schema): Schema
    {
        return $schema->components(self::$form === null ? [] : (self::$form)());
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components(self::$infolist === null ? [] : (self::$infolist)());
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('title')])
            ->recordActions(self::$recordActions === null ? [] : (self::$recordActions)());
    }

    public static function getPages(): array
    {
        return [
            'index' => ListExpenses::route('/'),
            'create' => CreateExpense::route('/create'),
            'edit' => EditExpense::route('/{record}/edit'),
        ];
    }
}
