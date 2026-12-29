<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Resources\Resource;

/** People, with no page of their own: what a project's members may name as their resource. */
class PersonResource extends Resource
{
    protected static ?string $model = Person::class;
}
