<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers;

use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Attributes\McpIgnore;

/** Its list is no tool, and its one action is served from the view page: the edit page leaves the manager out. */
#[McpIgnore]
#[McpAction('view:tasks:dissociate', scopes: ['projects:write'], abilities: ['see-projects'])]
class IgnoredTasksRelationManager extends TasksRelationManager {}
