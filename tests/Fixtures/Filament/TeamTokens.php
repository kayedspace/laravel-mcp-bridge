<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Filament\Pages\ManageMcpTokens;

/** An application's own tokens page, issuing only for some of the people it can see. */
class TeamTokens extends ManageMcpTokens
{
    protected static ?string $slug = 'team-tokens';

    protected static ?string $title = 'Team tokens';

    protected function issuableTo(Builder $owners): Builder
    {
        return $owners->where('email', '!=', 'person4@example.com');
    }
}
