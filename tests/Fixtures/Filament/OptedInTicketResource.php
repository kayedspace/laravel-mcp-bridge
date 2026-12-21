<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use KayedSpace\McpBridge\Attributes\McpTool;

/** A ticket resource that opts itself in and names no authority. */
#[McpTool]
class OptedInTicketResource extends TicketResource {}
