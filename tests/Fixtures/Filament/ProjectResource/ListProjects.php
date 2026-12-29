<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource;

class ListProjects extends ListRecords
{
    protected static string $resource = ProjectResource::class;
}
