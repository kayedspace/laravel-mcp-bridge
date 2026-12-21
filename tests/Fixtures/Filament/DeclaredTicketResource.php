<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpConfirm;
use KayedSpace\McpBridge\Attributes\McpGroup;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpRateLimit;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

/**
 * The ticket resource with its settings written on the class rather than
 * in `sources.filament.resources`, as a module would keep them.
 */
#[McpTool]
#[McpScope('tickets:read')]
#[McpAbility('view-tickets')]
#[McpOutput(withhold: ['author.name', 'status'])]
#[McpConfirm]
#[McpRateLimit(30)]
#[McpGroup('support')]
class DeclaredTicketResource extends TicketResource {}
