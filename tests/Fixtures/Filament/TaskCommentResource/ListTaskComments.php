<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskCommentResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\TaskCommentResource;

class ListTaskComments extends ListRecords
{
    protected static string $resource = TaskCommentResource::class;
}
