<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ReplyLogResource\ListReplyLog;
use KayedSpace\McpBridge\Tests\Fixtures\RulesTenant;
use RuntimeException;

/**
 * A resource whose table reads the current tenant while it is built, the
 * way one reading a tenant's settings does, so it cannot be read where no
 * tenant was started.
 */
class ReplyLogResource extends Resource
{
    protected static ?string $model = TicketReply::class;

    protected static ?string $slug = 'reply-log';

    public static function table(Table $table): Table
    {
        $tenant = RulesTenant::current() ?? throw new RuntimeException('No tenant is initialised.');

        return $table->columns([TextColumn::make('body')->description($tenant->key)]);
    }

    public static function getPages(): array
    {
        return ['index' => ListReplyLog::route('/')];
    }
}
