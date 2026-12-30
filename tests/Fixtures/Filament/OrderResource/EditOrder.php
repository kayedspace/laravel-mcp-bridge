<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;

use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\Wizard\Step;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;
use RuntimeException;

/** Every header action shape the source has to tell apart: served, refused and each outcome. */
class EditOrder extends EditRecord
{
    protected static string $resource = OrderResource::class;

    /** @var list<mixed> What ran, in order, so a test can see the lifecycle. */
    public static array $log = [];

    protected function afterSave(): void
    {
        if ($this->getRecord()->getAttribute('title') === 'Unsent') {
            Notification::make()->title('The customer was not told')->danger()->send();
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('publish')
                ->schema([
                    Section::make('Details')->schema([
                        TextInput::make('headline')->required()->maxLength(20),
                        TextInput::make('contact')->email(),
                    ]),
                    Select::make('status')->options(['draft' => 'Draft', 'live' => 'Live'])->required(),
                    DatePicker::make('publish_on'),
                    Toggle::make('notify'),
                    TextInput::make('reason')
                        ->visible(fn (Get $get): bool => $get('status') === 'draft')
                        ->required(),
                    Repeater::make('tags')->schema([TextInput::make('name')->required()])->defaultItems(0),
                    Hidden::make('source')->default('panel'),
                ])
                ->authorize('publish')
                ->before(function (): void {
                    static::$log[] = 'before';
                })
                ->after(function (): void {
                    static::$log[] = 'after';
                })
                ->action(function (array $data, Order $record): void {
                    static::$log[] = ['action', $data];
                    $record->update(['headline' => $data['headline'], 'status' => $data['status']]);
                })
                ->successNotificationTitle('Published')
                ->successRedirectUrl(fn (Order $record): string => OrderResource::getUrl('edit', ['record' => $record])),

            Action::make('archive')
                ->requiresConfirmation()
                ->color('danger')
                ->authorize('delete')
                ->action(fn (Order $record) => $record->update(['status' => 'archived'])),

            // Shown to an admin, and only while the panel's guard is the
            // default one, as it is in a browser on the panel.
            // Asks, or turns danger, only for some records: what a blank
            // record says at compile time is no answer.
            Action::make('reopen')
                ->requiresConfirmation(fn (Order $record): bool => $record->status === 'live')
                ->action(fn (Order $record) => $record->update(['status' => 'draft'])),

            Action::make('void')
                ->color(fn (Order $record): string => $record->status === 'live' ? 'danger' : 'gray')
                ->action(fn (Order $record) => $record->update(['status' => 'void'])),

            Action::make('secret')
                ->visible(fn (): bool => auth()->guard() === Filament::auth() && (bool) auth()->user()?->getAttribute('is_admin'))
                ->action(fn (Order $record) => $record->update(['status' => 'secret'])),

            Action::make('halts')
                ->action(function (Action $action, Order $record): void {
                    $record->update(['status' => 'halted']);
                    $action->failureNotificationTitle('Held for review');
                    $action->sendFailureNotification();
                    $action->halt();
                }),

            Action::make('cancels')
                ->before(fn (Action $action) => $action->cancel())
                ->action(fn (Order $record) => $record->update(['status' => 'cancelled'])),

            Action::make('fails')
                ->failureNotificationTitle('The courier refused it')
                ->action(fn (Action $action) => $action->failure()),

            // Catches what went wrong after part of it was saved, and only says so.
            Action::make('charge')
                ->action(function (Order $record): void {
                    static::$log[] = 'charge';
                    $record->update(['status' => 'charged']);
                    Notification::make()->title('The receipt was not sent')->body('<b>Mail is down</b>')->danger()->send();
                }),

            // Says it worked, and beside that what did not.
            Action::make('dispatch')
                ->action(function (): void {
                    Notification::make()->title('No courier today')->danger()->send();
                })
                ->successNotificationTitle('Dispatched'),

            Action::make('warn')
                ->action(function (): void {
                    Notification::make()->title('Low stock')->warning()->send();
                }),

            // Read in the picker's zone, a zone worked out per record, the
            // panel's, and a date with no time at all.
            Action::make('meet')
                ->schema([
                    DateTimePicker::make('starts_at')->timezone('Africa/Cairo'),
                    // Worked out for the record, as a person's or a schedule's zone is.
                    DateTimePicker::make('ends_at')->timezone(fn (?Order $record): string => $record?->exists ? 'Asia/Tokyo' : 'UTC'),
                    TimePicker::make('at')->seconds(false),
                    DatePicker::make('on')->label('Meeting day')->native(false),
                    // Compared with another field, which its rule names by state path.
                    DatePicker::make('until')->afterOrEqual('on'),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['meet', $data];
                }),

            // Its modal cannot say what it would do.
            Action::make('sulks')
                ->schema([DateTimePicker::make('at')])
                ->fillForm(fn (): array => throw new RuntimeException('sulked'))
                ->modalDescription(fn (): string => throw new RuntimeException('sulked'))
                ->action(fn () => null),

            Action::make('throws')
                ->action(fn () => throw new RuntimeException('boom')),

            Action::make('slugify')
                ->schema([
                    TextInput::make('name')->live()->afterStateUpdated(fn (?string $state, Set $set) => $set('slug', Str::slug((string) $state))),
                    TextInput::make('slug'),
                ])
                ->action(fn (array $data, Order $record) => $record->update(['title' => (string) $data['slug']])),

            Action::make('visit')->url('https://example.com'),

            Action::make('onboard')->steps([
                Step::make('One')->schema([TextInput::make('first')]),
            ])->action(fn () => null),

            Action::make('attach')
                ->schema([FileUpload::make('receipt')])
                ->action(fn () => null),

            Action::make('receipts')
                ->schema([Repeater::make('lines')->schema([TextInput::make('label'), FileUpload::make('scan')])])
                ->action(fn () => null),

            Action::make('perRecord')
                ->schema(fn (Order $record): array => [
                    TextInput::make($record->status === 'live' ? 'live_only' : 'draft_only'),
                    Hidden::make('stamp')->default('panel'),
                    TextInput::make('user_id'),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['perRecord', $data];
                }),

            Action::make('retitle')
                ->fillForm(fn (Order $record): array => ['title' => $record->title, 'note' => 'From the record'])
                ->schema([TextInput::make('title'), TextInput::make('note')])
                ->action(function (array $data): void {
                    static::$log[] = ['retitle', $data];
                }),

            // Choosing a country clears the city, as a person changing it would see.
            Action::make('locate')
                ->schema([
                    Select::make('country')->options(['eg' => 'Egypt', 'sa' => 'Saudi Arabia'])->live()->afterStateUpdated(fn (Set $set) => $set('city', null)),
                    TextInput::make('city'),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['locate', $data];
                }),

            Action::make('chain')
                ->extraModalFooterActions([Action::make('next')])
                ->action(function (): void {
                    static::$log[] = 'chain';
                }),

            Action::make('clash')
                ->schema([TextInput::make('id')])
                ->action(fn () => null),

            // The times offered follow the day chosen before them, as a booking form's do.
            Action::make('book')
                ->requiresConfirmation()
                ->modalHeading(fn (Order $record): string => "Book a slot for <b>{$record->title}</b>")
                ->modalDescription('The slot is held for a day.')
                ->schema([
                    Select::make('day')->options(['mon' => 'Monday', 'tue' => 'Tuesday'])->live()->required(),
                    Select::make('time')
                        ->options(fn (Get $get): array => match ($get('day')) {
                            'mon' => ['09:00' => 'Nine in the morning', '10:00' => 'Ten in the morning', '10:30' => 'Half past ten, taken'],
                            'tue' => ['14:00' => 'Two in the afternoon'],
                            default => [],
                        })
                        ->disableOptionWhen(fn (string $value): bool => $value === '10:30')
                        ->required(),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['book', $data];
                }),

            // Helper text, a labelled group, rule objects and closures, and choices found only by searching.
            Action::make('classify')
                ->schema([
                    Select::make('kind')->label('Kind')->options(['a' => 'A', 'b' => 'B'])->helperText('Only an A can be recorded.'),
                    Fieldset::make('Title')->schema([TextInput::make('title.ar')->label('Arabic'), TextInput::make('title.en')->label('English')]),
                    TextInput::make('code')->label('Code')->rules([fn () => Rule::unique('orders', 'title'), fn () => fn () => null]),
                    Select::make('related')->label('Related')->multiple()->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => collect(['1' => 'Alpha', '2' => 'Alphabet', '3' => 'Beta'])->filter(fn (string $label): bool => str_contains(strtolower($label), strtolower($search)))->all())
                        ->getOptionLabelsUsing(fn (array $values): array => $values)
                        ->optionsLimit(1),
                    Select::make('parent_id')->label('Under')->searchable()
                        ->getSearchResultsUsing(fn (string $search): array => ['9' => "Match {$search}"])
                        ->getOptionLabelUsing(fn ($value): string => (string) $value),
                    TagsInput::make('tags')->label('Tags'),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['classify', $data];
                }),

            // No form: the modal's words are all the person reads before agreeing.
            Action::make('settle')
                ->requiresConfirmation()
                ->modalDescription(fn (Order $record): string => 'Records '.number_format(strlen($record->title) * 125, 2).' EGP as paid.')
                ->action(function (): void {
                    static::$log[] = ['settle', []];
                }),

            // A field the form marks as a password under a name nothing redacts.
            Action::make('invite')
                ->schema([TextInput::make('email')->email(), TextInput::make('passphrase')->password()])
                ->action(function (array $data): void {
                    static::$log[] = ['invite', $data];
                }),

            // Fields named as secrets: one by security.redact, one nested,
            // and one in a Repeater's item, which a blank form has none of.
            Action::make('connect')
                ->schema([
                    TextInput::make('label'),
                    TextInput::make('client_secret'),
                    TextInput::make('credentials.api_key'),
                    Repeater::make('hooks')->schema([TextInput::make('url'), TextInput::make('signing_token')])->defaultItems(0),
                ])
                ->action(fn () => null),

            // A form built per record that asks for a PIN only on a live order.
            Action::make('unlock')
                ->schema(fn (Order $record): array => [
                    TextInput::make('note'),
                    ...($record->status === 'live' ? [TextInput::make('pin')->password()] : []),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['unlock', $data];
                }),

            // A form built per record whose times follow the day chosen.
            Action::make('reschedule')
                ->schema(fn (Order $record): array => [
                    Select::make('day')->options(['mon' => 'Monday', 'tue' => 'Tuesday'])->live()->required(),
                    Select::make('time')
                        ->options(fn (Get $get): array => match ($get('day')) {
                            'mon' => ['09:00' => "Nine, for {$record->title}"],
                            'tue' => ['14:00' => 'Two in the afternoon'],
                            default => [],
                        })
                        ->required(),
                    // Written down, but for this record only.
                    Select::make('room')->options(['keep' => "Keep {$record->title}", 'drop' => 'Drop']),
                    Repeater::make('extras')->schema([Select::make('kind')->options(['tea' => 'Tea', 'coffee' => 'Coffee'])])->defaultItems(0),
                    DateTimePicker::make('moved_to')->timezone('Africa/Cairo'),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['reschedule', $data];
                }),

            // Slots in a Repeater, each item's times following its own day.
            Action::make('plan')
                ->schema([
                    TextInput::make('note'),
                    Repeater::make('slots')->schema([
                        Select::make('day')->options(['mon' => 'Monday', 'tue' => 'Tuesday'])->live()->required(),
                        Select::make('time')
                            ->options(fn (Get $get): array => match ($get('day')) {
                                'mon' => ['09:00' => 'Nine in the morning', '10:00' => 'Ten in the morning'],
                                'tue' => ['14:00' => 'Two in the afternoon'],
                                default => [],
                            })
                            ->required(),
                    ])->defaultItems(0),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['plan', $data];
                }),

            // Filled from what is saved, as an edit modal is.
            Action::make('roster')
                ->fillForm(fn (Order $record): array => [
                    'lead' => "Lead of {$record->title}",
                    'shifts' => [['day' => 'mon', 'room' => 'A'], ['day' => 'tue', 'room' => 'B']],
                    'venue' => ['city' => 'Cairo', 'door' => '4'],
                ])
                ->schema([
                    TextInput::make('lead'),
                    Section::make()->statePath('venue')->schema([TextInput::make('city'), TextInput::make('door')]),
                    Repeater::make('shifts')->schema([TextInput::make('day'), Select::make('room')->options(['A' => 'Room A', 'B' => 'Room B'])])->defaultItems(0),
                ])
                ->action(function (array $data): void {
                    static::$log[] = ['roster', $data];
                }),

            DeleteAction::make(),
        ];
    }
}
