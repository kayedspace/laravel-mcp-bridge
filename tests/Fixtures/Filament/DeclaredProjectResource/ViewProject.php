<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\DeclaredProjectResource;

use KayedSpace\McpBridge\Tests\Fixtures\Filament\DeclaredProjectResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\ViewProject as Shown;

/** A page shows the relation managers of the resource it names. */
class ViewProject extends Shown
{
    protected static string $resource = DeclaredProjectResource::class;
}
