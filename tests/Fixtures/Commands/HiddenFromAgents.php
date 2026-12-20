<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Commands;

use KayedSpace\McpBridge\Attributes\McpIgnore;

#[McpIgnore]
trait HiddenFromAgents {}
