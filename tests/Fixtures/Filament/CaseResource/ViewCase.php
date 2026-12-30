<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource;

use Closure;
use Filament\Resources\Pages\ViewRecord;
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource;
use RuntimeException;

class ViewCase extends ViewRecord
{
    protected static string $resource = CaseResource::class;

    /** Stands in for a page that needs what only a browser's request carries. */
    public static bool $breaks = false;

    /** @var (Closure(Model): Model)|null What the page makes of the record it finds. */
    public static ?Closure $resolves = null;

    public bool $opened = false;

    public function mount(int|string $record): void
    {
        throw_if(self::$breaks, RuntimeException::class, 'No session.');

        parent::mount($record);

        $this->opened = true;
    }

    protected function resolveRecord(int|string $key): Model
    {
        $record = parent::resolveRecord($key);

        return self::$resolves === null ? $record : (self::$resolves)($record);
    }
}
