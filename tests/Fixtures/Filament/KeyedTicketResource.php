<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

/** Tickets whose pages are at a field their table does not show. */
class KeyedTicketResource extends TicketResource
{
    protected static ?string $recordRouteKeyName = 'notes';
}
