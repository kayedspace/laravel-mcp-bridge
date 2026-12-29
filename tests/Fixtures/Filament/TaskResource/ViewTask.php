<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource;

use Filament\Resources\Pages\ViewRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskResource;

class ViewTask extends ViewRecord
{
    protected static string $resource = TaskResource::class;
}
