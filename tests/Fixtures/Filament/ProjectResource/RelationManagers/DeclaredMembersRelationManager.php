<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpRateLimit;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTool;

/** What a `relations` entry says, on the class; and one attribute nothing here reads. */
#[McpTool]
#[McpScope('projects:read')]
#[McpAbility('see-projects')]
#[McpOutput(withhold: ['salary'])]
#[McpRateLimit(5)]
#[McpParam('name', withhold: true)]
class DeclaredMembersRelationManager extends MembersRelationManager {}
