<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource\CreateAccount;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource\EditAccount;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource\ListAccounts;

/** People's accounts, whose create and edit forms set a password, as most panels' do. */
class AccountResource extends Resource
{
    protected static ?string $model = PanelUser::class;

    protected static ?string $slug = 'accounts';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required(),
            TextInput::make('email')->email()->required(),
            TextInput::make('password')->password()->required(fn (string $operation): bool => $operation === 'create'),
            Select::make('kind')->options(['staff' => 'Staff', 'guest' => 'Guest'])->live()->dehydrated(false),
            Select::make('level')
                ->options(fn (Get $get): array => $get('kind') === 'staff' ? ['1' => 'Junior', '2' => 'Senior'] : ['0' => 'Visitor'])
                ->dehydrated(false),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAccounts::route('/'),
            'create' => CreateAccount::route('/create'),
            'edit' => EditAccount::route('/{record}/edit'),
        ];
    }
}
