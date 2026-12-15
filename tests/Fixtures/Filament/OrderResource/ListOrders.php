<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        return [
            'all' => Tab::make(),
            'live' => Tab::make()->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', 'live')),
            // Shown to an admin only.
            'archived' => Tab::make()
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('status', 'archived'))
                ->visible(fn (): bool => (bool) auth()->user()?->getAttribute('is_admin')),
        ];
    }

    /** The page narrows its own table, which the resource's query knows nothing of. */
    protected function getTableQuery(): Builder
    {
        return parent::getTableQuery()->where('title', '!=', 'Private');
    }
}
