<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\TicketResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TicketResource;

class ListTickets extends ListRecords
{
    protected static string $resource = TicketResource::class;
}
