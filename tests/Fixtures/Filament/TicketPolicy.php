<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

class TicketPolicy
{
    public function viewAny(PanelUser $user): bool
    {
        return $user->is_admin;
    }

    public function view(PanelUser $user, Ticket $ticket): bool
    {
        return $user->is_admin && $ticket->title !== 'Restricted';
    }
}
