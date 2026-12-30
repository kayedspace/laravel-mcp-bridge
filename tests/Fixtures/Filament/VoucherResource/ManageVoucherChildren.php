<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource;

use Filament\Actions\Action;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Voucher;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\VoucherResource;

/** A voucher's children, keyed by UUID too, with one record action. */
class ManageVoucherChildren extends ManageRelatedRecords
{
    protected static string $resource = VoucherResource::class;

    protected static string $relationship = 'children';

    public function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('code')])
            ->filters([Filter::make('unspent')->toggle()->default()->query(fn (Builder $query): Builder => $query->where('code', '!=', 'spent'))])
            ->recordActions([
                Action::make('stamp')->action(fn (Voucher $record) => $record->update(['code' => 'stamped'])),
            ]);
    }
}
