<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource;

use Filament\Resources\Pages\ViewRecord;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource;
use RuntimeException;

class ViewCase extends ViewRecord
{
    protected static string $resource = CaseResource::class;

    /** Stands in for a page that needs what only a browser's request carries. */
    public static bool $breaks = false;

    public bool $opened = false;

    public function mount(int|string $record): void
    {
        throw_if(self::$breaks, RuntimeException::class, 'No session.');

        parent::mount($record);

        $this->opened = true;
    }
}
