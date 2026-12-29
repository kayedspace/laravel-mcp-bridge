<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Resources\ParentResourceRegistration;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskCommentResource\ListTaskComments;

/** Nested twice, a comment in a task in a project, with no page but its list. */
class TaskCommentResource extends Resource
{
    protected static ?string $model = TaskComment::class;

    public static function getParentResourceRegistration(): ?ParentResourceRegistration
    {
        return TaskResource::asParent()->relationship('comments')->inverseRelationship('task');
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('body')]);
    }

    public static function getPages(): array
    {
        return ['index' => ListTaskComments::route('/')];
    }
}
