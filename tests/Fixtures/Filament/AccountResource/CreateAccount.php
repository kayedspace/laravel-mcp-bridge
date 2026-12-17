<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource;

use Filament\Resources\Pages\CreateRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\AccountResource;

class CreateAccount extends CreateRecord
{
    protected static string $resource = AccountResource::class;
}
