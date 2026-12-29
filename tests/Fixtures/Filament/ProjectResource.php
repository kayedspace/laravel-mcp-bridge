<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\EditProject;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\ListProjects;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\ManageProjectMembers;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers\MembersRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers\TasksRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\ViewProject;

/**
 * A project with people attached to it, some of what they are held on the
 * link, and tasks that may belong to no project: one relation manager in a
 * group and one given a property, and a page that manages the people.
 */
class ProjectResource extends Resource
{
    protected static ?string $model = Project::class;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('hidden', false);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')]);
    }

    public static function getRelations(): array
    {
        return [
            RelationGroup::make('Work', [
                // Only the open ones, which nothing but the property says.
                TasksRelationManager::make(['done' => false]),
            ]),
            MembersRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProjects::route('/'),
            'view' => ViewProject::route('/{record}'),
            'edit' => EditProject::route('/{record}/edit'),
            'people' => ManageProjectMembers::route('/{record}/people'),
        ];
    }
}
