<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Actions\Action;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource\ListVouchers;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource\ManageVoucherChildren;

/** Vouchers keyed by UUID, deleted softly, with record actions on its table and a page for each voucher's children. */
class VoucherResource extends Resource
{
    protected static ?string $model = Voucher::class;

    /** Set by a test, for a resource whose URL carries something other than the id. */
    public static ?string $keyedBy = null;

    public static function getRecordRouteKeyName(): ?string
    {
        return static::$keyedBy;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('code')])
            ->filters([TrashedFilter::make()])
            ->recordActions([
                Action::make('void')->requiresConfirmation()->action(fn (Voucher $record) => $record->update(['code' => 'void'])),
                Action::make('recode')->schema([TextInput::make('filter')])->action(fn (array $data, Voucher $record) => $record->update(['code' => $data['filter']])),
                RestoreAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return ['index' => ListVouchers::route('/'), 'children' => ManageVoucherChildren::route('/{record}/children')];
    }
}
