<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;

use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\RelationManagers\NotesRelationManager as Shown;

/** The same notes, in the table whoever is not an admin is shown, whose button no agent has. */
#[McpAction('reword', exclude: true)]
class ClerkNotesRelationManager extends Shown
{
    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return ! parent::canViewForRecord($ownerRecord, $pageClass);
    }
}
