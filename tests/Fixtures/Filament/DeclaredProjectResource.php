<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use KayedSpace\McpBridge\Tests\Fixtures\Filament\DeclaredProjectResource\ViewProject;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers\DeclaredMembersRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers\IgnoredTasksRelationManager;

/** The project resource with its lists of related records declared on what shows them. */
class DeclaredProjectResource extends ProjectResource
{
    public static function getRelations(): array
    {
        return [DeclaredMembersRelationManager::class, IgnoredTasksRelationManager::class];
    }

    public static function getPages(): array
    {
        return [...parent::getPages(), 'view' => ViewProject::route('/{record}')];
    }
}
