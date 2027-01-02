<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Attributes\McpParam;

/**
 * The order resource with its action entries written on the class rather
 * than in `sources.filament.actions`, as a module would keep them.
 */
#[McpAction(['edit:publish', 'table:rename'], scopes: ['orders:write'], abilities: ['change-orders'])]
#[McpAction('edit:archive', scopes: ['orders:write'], abilities: ['change-orders'], confirm: false, rateLimit: '5/minute')]
#[McpAction('view:flag', scopes: ['orders:write'], abilities: ['change-orders'], confirm: true, preview: ['status'], name: 'mark_order')]
#[McpAction('create:create', scopes: ['orders:write'], abilities: ['change-orders'], withholdInput: ['status'], readForm: true)]
#[McpAction(['edit:delete', 'table:delete'], exclude: true)]
#[McpAction('edit:save', confirm: true)]
#[McpParam('headline', withhold: true)]
class DeclaredOrderResource extends OrderResource {}
