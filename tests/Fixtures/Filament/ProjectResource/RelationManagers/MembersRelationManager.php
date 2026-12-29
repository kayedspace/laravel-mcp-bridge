<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\ProjectResource\RelationManagers;

use Filament\Actions\AttachAction;
use Filament\Actions\DetachAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** The people on a project, their role kept on the link between the two. */
class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    /** Set by a test: whether a person may be on a project twice. */
    public static bool $twice = false;

    /** Set by a test: the resource the people belong to. */
    public static ?string $linkedResource = null;

    public static function getRelatedResource(): ?string
    {
        return static::$linkedResource;
    }

    public function getTabs(): array
    {
        return [
            'all' => Tab::make(),
            'leads' => Tab::make()->modifyQueryUsing(fn (Builder $query): Builder => $query->where('memberships.role', 'lead')),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('name')
            ->allowDuplicates(static::$twice)
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('email')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('salary')->sortable()->visible(fn (): bool => (bool) auth()->user()?->getAttribute('is_admin')),
                TextColumn::make('pivot.role'),
                TextColumn::make('pivot.token'),
                // The same one, as Filament selects it onto the person.
                TextColumn::make('token'),
            ])
            ->filters([
                SelectFilter::make('role')->options(['lead' => 'Lead', 'guest' => 'Guest'])->attribute('memberships.role'),
            ])
            ->headerActions([
                AttachAction::make()->schema(fn (AttachAction $action): array => [$action->getRecordSelect(), TextInput::make('role')->required()]),
                // Another field of its form has the name a search would take.
                AttachAction::make('seat')->schema(fn (AttachAction $action): array => [$action->getRecordSelect(), TextInput::make('search')]),
            ])
            ->recordActions([
                EditAction::make()->schema([TextInput::make('name')->required(), TextInput::make('role')->required()]),
                DetachAction::make(),
            ]);
    }
}
