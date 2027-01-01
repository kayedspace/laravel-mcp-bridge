<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\RelationManagers;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderNote;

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
            ->recordActions([
                DeleteAction::make(),
                // Asks for what the note says now, as an application's own often does.
                Action::make('reword')
                    ->schema(fn (OrderNote $record): array => [
                        TextInput::make('body')->placeholder(Str::upper((string) $record->body))->required(),
                        TextInput::make('reason')->visible(fn (OrderNote $record): bool => str_starts_with((string) $record->body, 'Signed')),
                    ])
                    ->action(fn (array $data, OrderNote $record) => $record->update(['body' => $data['body']])),
            ]);
    }
}
