<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderNote;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

/**
 * An order's notes on a page of their own, shown to an admin only: a
 * header action on the order itself, a create in the table's header, and
 * record actions on one note, one of them guarded by a closure.
 */
class ManageOrderNotes extends ManageRelatedRecords
{
    protected static string $resource = OrderResource::class;

    protected static string $relationship = 'notes';

    /** Set by a test: the resource whose pages the create, edit and view buttons open. */
    public static ?string $linkedResource = null;

    public static function getRelatedResource(): ?string
    {
        return static::$linkedResource;
    }

    /** @param array<string, mixed> $parameters */
    public static function canAccess(array $parameters = []): bool
    {
        return (bool) auth()->user()?->getAttribute('is_admin') && parent::canAccess($parameters);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('body')->required()->maxLength(100),
            TextInput::make('user_id')->numeric(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('stamp')->action(fn () => $this->getRecord()->update(['headline' => 'Noted'])),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('body')])
            // A note marked private is one this table never shows.
            ->modifyQueryUsing(fn ($query) => $query->where('body', '!=', 'private'))
            ->headerActions([
                CreateAction::make(),
                // Never a link, whatever the related resource: a modal, a
                // click handler kept, and a create of another model.
                CreateAction::make('jot')->modal(),
                CreateAction::make('quick')->livewireClickHandlerEnabled(),
                CreateAction::make('copy')->model(Order::class),
            ])
            ->recordActions([
                Action::make('pin')->action(fn (OrderNote $record) => $record->update(['body' => "Pinned: {$record->body}"])),
                DeleteAction::make(),
                EditAction::make(),
                ViewAction::make(),
            ]);
    }
}
