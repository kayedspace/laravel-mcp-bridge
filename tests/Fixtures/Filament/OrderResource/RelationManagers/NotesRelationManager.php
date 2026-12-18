<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\RelationManagers;

use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/** Notes on an order, shown on its pages to an admin only. */
class NotesRelationManager extends RelationManager
{
    protected static string $relationship = 'notes';

    /** Set by a test: the resource the notes belong to. */
    public static ?string $linkedResource = null;

    public static function getRelatedResource(): ?string
    {
        return static::$linkedResource;
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return (bool) auth()->user()?->getAttribute('is_admin');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('body')->required()->maxLength(100),
            TextInput::make('user_id')->numeric(),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('body')])
            ->headerActions([CreateAction::make()])
            ->recordActions([DeleteAction::make()]);
    }
}
