<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Illuminate\Database\Eloquent\Relations\Pivot;

/** A person's place on a project, with a token its own model hides. */
class Membership extends Pivot
{
    protected $table = 'memberships';

    public $incrementing = true;

    protected $hidden = ['token'];
}
