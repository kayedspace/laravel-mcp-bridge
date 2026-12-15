<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

/** Owners edit and delete their own orders; only an admin publishes. */
class OrderPolicy
{
    public function viewAny(PanelUser $user): bool
    {
        return true;
    }

    public function view(PanelUser $user, Order $order): bool
    {
        return true;
    }

    public function create(PanelUser $user): bool
    {
        return $user->panel_access;
    }

    public function update(PanelUser $user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }

    public function delete(PanelUser $user, Order $order): bool
    {
        return $user->id === $order->user_id;
    }

    public function publish(PanelUser $user, Order $order): bool
    {
        return $user->is_admin;
    }
}
