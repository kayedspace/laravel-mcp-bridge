<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource;

class ListAccounts extends ListRecords
{
    protected static string $resource = AccountResource::class;
}
