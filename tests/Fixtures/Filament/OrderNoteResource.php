<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Resources\Resource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\CreateOrder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\EditOrder;

/** A resource for notes with create and edit pages, which a notes table can link its buttons to. */
class OrderNoteResource extends Resource
{
    protected static ?string $model = OrderNote::class;

    public static function getPages(): array
    {
        return ['create' => CreateOrder::route('/create'), 'edit' => EditOrder::route('/{record}/edit')];
    }
}
