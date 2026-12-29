<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource;

use Filament\Resources\Pages\EditRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers\MembersRelationManager;

/** Shows the people and not the tasks, though the resource registers both. */
class EditProject extends EditRecord
{
    protected static string $resource = ProjectResource::class;

    public function getRelationManagers(): array
    {
        return array_filter(parent::getRelationManagers(), fn (mixed $manager): bool => $manager === MembersRelationManager::class);
    }
}
