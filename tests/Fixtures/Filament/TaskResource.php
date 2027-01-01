<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource\CreateTask;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource\EditTask;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource\ListTasks;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource\RelationManagers\CommentsRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource\ViewTask;

/** Tasks nested under their project, whose key the panel carries in the URL. */
class TaskResource extends Resource
{
    protected static ?string $model = Task::class;

    protected static ?string $parentResource = ProjectResource::class;

    public static function form(Schema $schema): Schema
    {
        // Reads the parent as the page holds it, which a build has only a blank one of.
        return $schema->components([
            // Shown, and named as the inputs a tool has of its own.
            TextInput::make('id')->disabled(),
            Section::make()->disabled()->schema([TextInput::make('project_id')]),
            TextInput::make('title')->required()->helperText(fn (Page $livewire): string => 'In '.$livewire->getParentRecord()?->getAttribute('name')),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([TextEntry::make('title'), TextEntry::make('project.name')]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('title')->sortable()])->recordActions([
            Action::make('finish')->action(fn (Task $record) => $record->update(['done' => true])),
        ]);
    }

    public static function getRelations(): array
    {
        return [CommentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTasks::route('/'),
            'create' => CreateTask::route('/create'),
            'view' => ViewTask::route('/{record}'),
            'edit' => EditTask::route('/{record}/edit'),
        ];
    }
}
