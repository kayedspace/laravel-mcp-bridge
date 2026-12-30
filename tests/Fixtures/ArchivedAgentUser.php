<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures;

use Illuminate\Database\Eloquent\SoftDeletes;

/** A user model whose people are deleted softly, so what their agents did is still theirs. */
class ArchivedAgentUser extends AgentUser
{
    use SoftDeletes;
}
