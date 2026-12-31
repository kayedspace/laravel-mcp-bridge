<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource\RelationManagers;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskComment;

class CommentsRelationManager extends RelationManager
{
    protected static string $relationship = 'comments';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('body')])->recordActions([
            DeleteAction::make(),
            Action::make('reword')
                ->schema([TextInput::make('comment_id')->disabled(), TextInput::make('body')->required()])
                ->action(fn (TaskComment $record, array $data) => $record->update($data)),
        ]);
    }
}
