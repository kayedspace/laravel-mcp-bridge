<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource\ClerkNotesRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource\CreateOrder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource\EditOrder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource\ListOrders;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource\ManageOrderNotes;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource\NotesRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ViewOrder;

/** The order resource with each action declared on the class that has its button. */
class BesideOrderResource extends OrderResource
{
    public static function getRelations(): array
    {
        return [NotesRelationManager::class, ClerkNotesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'create' => CreateOrder::route('/create'),
            'view' => ViewOrder::route('/{record}'),
            'edit' => EditOrder::route('/{record}/edit'),
            'notes' => ManageOrderNotes::route('/{record}/notes'),
        ];
    }
}
