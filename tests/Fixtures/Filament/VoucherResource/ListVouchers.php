<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource;

use Filament\Resources\Pages\ListRecords;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource;

class ListVouchers extends ListRecords
{
    protected static string $resource = VoucherResource::class;
}
