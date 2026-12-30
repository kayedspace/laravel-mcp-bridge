<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

/** The aliased table, over tickets that hide some of what it compares. */
class HidingTicketResource extends AliasedTicketResource
{
    protected static ?string $model = HidingTicket::class;
}
