<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\BesideOrderResource;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\RelationManagers\NotesRelationManager as Shown;

/** Shown on the view page and the edit page. Its scope and ability are its list's, and no action's. */
#[McpScope('orders:read')]
#[McpAbility('change-orders')]
#[McpAction('reword', scopes: ['orders:write'], abilities: ['change-orders'], withholdInput: ['reason'], name: 'reword_note')]
#[McpAction('create')]
#[McpAction('delete', exclude: true)]
class NotesRelationManager extends Shown {}
