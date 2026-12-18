<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource\ListVouchers;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource\ManageVoucherChildren;

/** Vouchers keyed by UUID, with one confirmed record action and a page for each voucher's children. */
class VoucherResource extends Resource
{
    protected static ?string $model = Voucher::class;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('code')])
            ->recordActions([
                Action::make('void')->requiresConfirmation()->action(fn (Voucher $record) => $record->update(['code' => 'void'])),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListVouchers::route('/'), 'children' => ManageVoucherChildren::route('/{record}/children')];
    }
}
