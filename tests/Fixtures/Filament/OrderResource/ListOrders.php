<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;
use RuntimeException;

class ListOrders extends ListRecords
{
    protected static string $resource = OrderResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Links to the create page, which the resource has.
            CreateAction::make(),
            Action::make('archiveDrafts')
                ->requiresConfirmation()
                ->action(fn () => Order::query()->where('status', 'draft')->update(['status' => 'archived'])),
        ];
    }

    /** Set by a test, for tabs that cannot be read without a request, as a badge counting a tenant's rows cannot. */
    public static bool $tabsNeedRequest = false;

    /** @return array<string, Tab> */
    public function getTabs(): array
    {
        if (static::$tabsNeedRequest) {
            throw new RuntimeException('No tenant is initialised.');
        }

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
