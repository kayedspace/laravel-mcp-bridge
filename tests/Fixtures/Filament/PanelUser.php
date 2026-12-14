<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Foundation\Auth\User;
use KayedSpace\McpBridge\Concerns\HasMcpTokens;

/**
 * A user who signs in to the panel and also holds agent tokens, the way one
 * account usually does both.
 *
 * @property int $id
 * @property bool $is_admin
 */
class PanelUser extends User implements FilamentUser
{
    use HasMcpTokens;

    protected $table = 'users';

    protected $guarded = [];

    protected $hidden = ['password'];

    protected $casts = ['is_admin' => 'boolean', 'panel_access' => 'boolean'];

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->panel_access;
    }
}
