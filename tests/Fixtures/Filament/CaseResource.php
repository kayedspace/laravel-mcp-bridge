<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource\ListCases;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource\ViewCase;
use RuntimeException;

/**
 * Tickets whose columns and entries are shown or hidden in each way a panel
 * can decide it: by the person, by the record, by an item of the record, by
 * the page, with a plain boolean worked out per request, and by a closure
 * that fails.
 */
class CaseResource extends Resource
{
    protected static ?string $model = Ticket::class;

    protected static ?string $slug = 'cases';

    /** Set by a test, for a confirmation that names the record by it. */
    public static ?string $titled = null;

    /** Set by a test, for layouts that show the records a ticket is linked to. */
    public static bool $linked = false;

    public static function getRecordTitleAttribute(): ?string
    {
        return self::$titled;
    }

    public static function lead(): bool
    {
        return auth()->user()?->getAttribute('name') === 'Lead';
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('title')->sortable(),
            TextColumn::make('status')->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('notes')->hidden(fn (?Ticket $record): bool => $record?->getAttribute('status') === 'sealed'),
            TextColumn::make('internal_code')->visible(fn (): bool => self::lead())->sortable(),
            // Decided while the table is built, so for nobody at build time.
            TextColumn::make('author.name')->hidden(auth()->user()?->getAttribute('name') === 'Clerk'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('title'),
            TextEntry::make('notes')->hidden(fn (Ticket $record): bool => $record->getAttribute('status') === 'sealed'),
            Section::make('Internal')->visible(fn (): bool => self::lead())->schema([
                TextEntry::make('internal_code'),
            ]),
            // One name twice: the value for the lead, a mask for the rest.
            TextEntry::make('author.name')->visible(fn (): bool => self::lead()),
            TextEntry::make('author.name')->state(fn (): string => 'masked')->hidden(fn (): bool => self::lead()),
            // Known only to a page that was mounted.
            TextEntry::make('status')->visible(fn (ViewCase $livewire): bool => $livewire->opened),
            TextEntry::make('created_at')->hiddenOn(ViewCase::class),
            Section::make('Dates')->schema([
                TextEntry::make('updated_at')->visible(fn (): bool => throw new RuntimeException('No answer.')),
            ]),
            TextEntry::make('archived')->visibleJs('true'),
            // On no ticket: a page works them out as it finds its record.
            TextEntry::make('replies_count')->visible(fn (): bool => ViewCase::$resolves !== null),
            TextEntry::make('secret')->visible(fn (): bool => ViewCase::$resolves !== null),
            RepeatableEntry::make('replies')->schema([
                TextEntry::make('id'),
                TextEntry::make('body')->hidden(fn (TicketReply $record): bool => str_starts_with($record->getAttribute('body'), 'Private')),
                TextEntry::make('ticket_id')->visible(fn (): bool => self::lead()),
                ...(self::$linked ? [Group::make()->relationship('ticket')->schema([
                    TextEntry::make('title'),
                    Section::make('By')->relationship('author')->schema([TextEntry::make('name')->visible(fn (): bool => self::lead())]),
                ])] : []),
            ]),
            ...(self::$linked ? [
                Section::make('Author')->relationship('author')->schema([
                    // Asked of the author, not of the ticket.
                    TextEntry::make('email')->visible(fn (?PanelUser $record): bool => $record?->getAttribute('name') === 'Lead'),
                    TextEntry::make('id'),
                    TextEntry::make('password'),
                ]),
                Group::make()->relationship('author')->visible(fn (): bool => self::lead())->schema([TextEntry::make('is_admin')]),
                Group::make()->relationship('author')->statePath('other')->schema([TextEntry::make('panel_access')]),
                Group::make()->statePath('meta')->schema([TextEntry::make('flag')]),
            ] : []),
        ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCases::route('/'),
            'view' => ViewCase::route('/{record}'),
        ];
    }
}
