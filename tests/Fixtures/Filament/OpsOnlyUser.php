<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Panel;

/** A panel user only the `ops` panel lets in, who counts how often a panel was asked. */
class OpsOnlyUser extends PanelUser
{
    public static int $asked = 0;

    public function canAccessPanel(Panel $panel): bool
    {
        self::$asked++;

        return $panel->getId() === 'ops';
    }
}
