<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTimeout;
use KayedSpace\McpBridge\Attributes\McpTool;

/** A ticket resource carrying attributes no setting of a resource reads. */
#[McpTool(description: 'Tickets.')]
#[McpScope('tickets:read')]
#[McpAbility('view-tickets')]
#[McpTimeout(5)]
class LoudTicketResource extends TicketResource {}
