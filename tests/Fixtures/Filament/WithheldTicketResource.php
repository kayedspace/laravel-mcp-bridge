<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use KayedSpace\McpBridge\Attributes\McpOutput;

/**
 * A ticket resource served by `expose = all` that only withholds, as most
 * resources of a panel do.
 */
#[McpOutput(withhold: ['secret'])]
class WithheldTicketResource extends TicketResource {}
