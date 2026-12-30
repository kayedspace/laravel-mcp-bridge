<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use KayedSpace\McpBridge\Tests\Fixtures\Dossier;

class DossierPolicy
{
    public function create(Authenticatable $user): bool
    {
        return true;
    }

    public function update(Authenticatable $user, Dossier $dossier): bool
    {
        return true;
    }
}
