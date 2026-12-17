<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Resources\Resource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\CreateOrder;

/** A resource for notes with a create page, which a notes table can link its create button to. */
class OrderNoteResource extends Resource
{
    protected static ?string $model = OrderNote::class;

    public static function getPages(): array
    {
        return ['create' => CreateOrder::route('/create')];
    }
}
