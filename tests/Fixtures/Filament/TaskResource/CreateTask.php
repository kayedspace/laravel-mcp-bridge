<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource;

use Filament\Resources\Pages\CreateRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource;

class CreateTask extends CreateRecord
{
    protected static string $resource = TaskResource::class;
}
