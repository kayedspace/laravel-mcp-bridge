<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource;

use Filament\Resources\Pages\EditRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource;

class EditAccount extends EditRecord
{
    protected static string $resource = AccountResource::class;
}
