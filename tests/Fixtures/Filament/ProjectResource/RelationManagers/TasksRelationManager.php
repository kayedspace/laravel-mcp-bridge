<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers;

use Filament\Actions\AssociateAction;
use Filament\Actions\DissociateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** A project's tasks, narrowed by a property the resource gives it. */
class TasksRelationManager extends RelationManager
{
    protected static string $relationship = 'tasks';

    public ?bool $done = null;

    /** The page it is on shows it to be changed too, though it only shows the project. */
    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('title')
            ->inverseRelationship('project')
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->done === null ? $query : $query->where('done', $this->done))
            ->columns([TextColumn::make('title')])
            ->headerActions([AssociateAction::make()])
            ->recordActions([DissociateAction::make()]);
    }
}
