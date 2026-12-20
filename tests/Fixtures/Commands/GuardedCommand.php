<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Commands;

use Illuminate\Console\Command;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;

/** A base class whose scope and ability the commands extending it do not take on. */
#[McpScope('ops:guarded')]
#[McpAbility('guard-commands')]
abstract class GuardedCommand extends Command {}
