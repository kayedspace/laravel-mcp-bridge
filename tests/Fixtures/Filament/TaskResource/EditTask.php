<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource;

use Filament\Resources\Pages\EditRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource;

class EditTask extends EditRecord
{
    protected static string $resource = TaskResource::class;
}
