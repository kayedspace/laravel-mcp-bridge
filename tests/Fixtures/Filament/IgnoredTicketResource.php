<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

/** A ticket resource that opts in and switches itself off, which wins. */
#[McpTool]
#[McpIgnore]
#[McpScope('tickets:read')]
#[McpAbility('view-tickets')]
class IgnoredTicketResource extends TicketResource {}
