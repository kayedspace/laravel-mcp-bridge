<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\CreateOrder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\EditOrder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ListOrders;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ManageOrderNotes;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\RelationManagers\NotesRelationManager;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\ViewOrder;

/**
 * A resource whose query hides hidden orders, so an action on one has to
 * answer as if it did not exist, whose table narrows that further per
 * person, with record actions on its table: one the policy guards, one
 * nothing guards but the query, and a bulk one.
 */
class OrderResource extends Resource
{
    protected static ?string $model = Order::class;

    protected static ?string $recordTitleAttribute = 'title';

    /** Whether the form asks for a time, in a zone of its own. */
    public static bool $timed = false;

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('hidden', false);
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(50),
            Select::make('status')->options(['draft' => 'Draft', 'live' => 'Live'])->default('draft'),
            // Named in security.fill_from_auth: the agent never sends it.
            TextInput::make('user_id')->numeric(),
            ...(static::$timed ? [DateTimePicker::make('created_at')->timezone('Africa/Cairo')] : []),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('title')->searchable()->sortable(),
                TextColumn::make('status')->sortable(),
            ])
            ->defaultSort('title')
            ->filters([
                // On unless the person clears it.
                Filter::make('not_void')->toggle()->default()->query(fn (Builder $query): Builder => $query->where('status', '!=', 'void')),
                SelectFilter::make('status')->options(['draft' => 'Draft', 'live' => 'Live', 'archived' => 'Archived']),
                TernaryFilter::make('headline')->nullable(),
                Filter::make('created')
                    ->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data): Builder => $query
                        ->when($data['from'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '>=', $date))
                        ->when($data['until'] ?? null, fn (Builder $query, string $date): Builder => $query->whereDate('created_at', '<=', $date))),
                // Its options are rows of a relationship, sent by key.
                SelectFilter::make('author')->relationship('user', 'name')->preload(),
                // Offered to an admin only, as the page would show it.
                SelectFilter::make('owner')
                    ->attribute('user_id')
                    ->options(fn (): array => PanelUser::query()->pluck('name', 'id')->all())
                    ->visible(fn (): bool => (bool) auth()->user()?->getAttribute('is_admin')),
            ])
            // A clerk sees their own orders and an admin every one: a scope
            // only the table applies, beyond the resource's query.
            ->modifyQueryUsing(fn (Builder $query): Builder => auth()->user()?->getAttribute('is_admin') ? $query : $query->where('user_id', auth()->id()))
            ->recordActions([
                Action::make('rename')
                    ->schema([TextInput::make('title')->required()->maxLength(10)])
                    ->authorize('update')
                    ->action(fn (array $data, Order $record) => $record->update(['title' => $data['title']])),
                Action::make('touch')
                    ->action(fn (Order $record) => $record->update(['status' => 'touched'])),
                DeleteAction::make(),
                // Filament links them to the edit and view pages, so they never run here.
                EditAction::make(),
                ViewAction::make(),
            ])
            ->toolbarActions([
                BulkAction::make('purge')->action(fn () => null),
            ]);
    }

    public static function getRelations(): array
    {
        return [NotesRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListOrders::route('/'),
            'create' => CreateOrder::route('/create'),
            'view' => ViewOrder::route('/{record}'),
            'edit' => EditOrder::route('/{record}/edit'),
            'notes' => ManageOrderNotes::route('/{record}/notes'),
        ];
    }
}
