<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource;

use Filament\Actions\AttachAction;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource;

class ManageProjectMembers extends ManageRelatedRecords
{
    protected static string $resource = ProjectResource::class;

    protected static string $relationship = 'members';

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->columns([TextColumn::make('name')])
            ->headerActions([
                AttachAction::make('invite')->preloadRecordSelect(),
                AttachAction::make('gather')->multiple(),
            ]);
    }
}
