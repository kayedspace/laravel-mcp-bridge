<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Arr;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Expense;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource\EditExpense;
use Livewire\Livewire;

/*
 * What a form becomes once answers are in it: an answer can bring a field
 * into the form, close one, or work one out, and what an agent may fill is
 * asked of the form as it stands then.
 */

beforeEach(function (): void {
    serveExpensesPanel();

    $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']];
    $this->serve = function (Closure $form, array $settings = []) use ($authority): void {
        ExpenseResource::$form = $form;
        ExpenseResource::$actions = fn (): array => [
            Action::make('adjust')
                ->schema(fn (?Expense $record): array => $form())
                ->fillForm(fn (Expense $record): array => $record->attributesToArray())
                ->action(fn (array $data, Expense $record) => $record->update($data)),
        ];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => array_fill_keys(['create:create', 'edit:save', 'edit:adjust'], [...$authority, ...$settings])]);
        $this->refreshMcpTools();
    };
    $this->expense = Expense::query()->create(['title' => 'Taxi', 'meta' => ['note' => 'Late'], 'lines' => []]);
    $this->agent = expenseAgent();
    $this->save = fn (array $answers): ToolResult => $this->callMcpTool('filament_save_expense', ['id' => $this->expense->id, ...$answers], $this->agent);
    $this->adjust = fn (array $answers): ToolResult => $this->callMcpTool('filament_adjust_expense', ['id' => $this->expense->id, 'data' => $answers], $this->agent);
    $this->create = fn (array $answers): ToolResult => $this->callMcpTool('filament_create_expense', $answers, $this->agent);
    $this->trail = function (): array {
        app(DeferredCallbackCollection::class)->invoke();

        return McpAuditEntry::query()->latest('id')->firstOrFail()->arguments;
    };
});

afterEach(function (): void {
    if (class_exists(Panel::class)) {
        ExpenseResource::$form = ExpenseResource::$fill = ExpenseResource::$infolist = ExpenseResource::$actions = ExpenseResource::$recordActions = null;
    }
});

describe('a field another answer brings into the form', function (): void {
    /** A group that holds a note, and this field in its place once the title names it. */
    function bringsIn(Component $field): Closure
    {
        return fn (): array => [
            TextInput::make('title'),
            Section::make()->statePath('meta')->schema(fn (Get $get): array => [$get('title') === 'Bring' ? $field : TextInput::make('note')]),
        ];
    }

    /** The same for a list's item, asked by an answer of the item. */
    function itemBringsIn(Closure $field, bool $builder = false): Closure
    {
        $item = fn (): array => [TextInput::make('kind'), Group::make(fn (Get $get): array => $get('kind') === 'bring' ? [$field()] : [])];

        return fn (): array => [TextInput::make('title'), $builder
            ? Builder::make('lines')->blocks([Block::make('fare')->schema($item())])
            : Repeater::make('lines')->schema($item())];
    }

    it('takes no path of a file', function (bool $files): void {
        config()->set('mcp-bridge.sources.filament.files', $files);
        Storage::fake('receipts');
        ($this->serve)(bringsIn(FileUpload::make('photo')->disk('receipts')));

        expect(($this->save)(['title' => 'Bring', 'meta' => ['photo' => 'existing/other.pdf']])->structured['errors'] ?? [])->toHaveKey('meta.photo')
            ->and(($this->adjust)(['title' => 'Bring', 'meta' => ['photo' => ['existing/other.pdf']]])->structured['errors'] ?? [])->toHaveKey('data.meta.photo');

        ($this->serve)(itemBringsIn(fn (): FileUpload => FileUpload::make('photo')->disk('receipts')));

        expect(($this->save)(['lines' => [['kind' => 'bring', 'photo' => 'existing/other.pdf']]])->structured['errors'] ?? [])->toHaveKey('lines.0.photo')
            ->and($this->expense->refresh()->meta)->toBe(['note' => 'Late'])
            ->and($this->expense->lines)->toBe([]);
    })->with(['files off' => false, 'files on' => true]);

    it('takes no secret, and leaves none in the trail', function (): void {
        ($this->serve)(bringsIn(TextInput::make('pin')->password()));

        expect(($this->save)(['title' => 'Bring', 'meta' => ['pin' => 'secret123']])->structured['errors']['meta.pin'][0] ?? '')->toContain('is a secret')
            ->and(json_encode(($this->trail)()))->not->toContain('secret123')
            ->and(($this->adjust)(['title' => 'Bring', 'meta' => ['pin' => 'secret123']])->structured['errors'] ?? [])->toHaveKey('data.meta.pin')
            ->and(json_encode(($this->trail)()))->not->toContain('secret123');

        foreach ([[false, fn (array $item): array => $item], [true, fn (array $item): array => ['type' => 'fare', 'data' => $item]]] as [$builder, $as]) {
            ($this->serve)(itemBringsIn(fn (): TextInput => TextInput::make('pin')->password(), $builder));

            $refused = ($this->save)(['lines' => [$as(['kind' => 'none', 'colour' => 'red']), $as(['kind' => 'bring', 'pin' => 'secret123'])]]);

            expect(implode(' ', array_keys($refused->structured['errors'] ?? [])))->toContain('.pin', '.colour')
                ->and(json_encode(($this->trail)()))->not->toContain('secret123');
        }

        expect($this->expense->refresh()->meta)->toBe(['note' => 'Late'])->and($this->expense->lines)->toBe([]);
    });

    it('is held to the secret or the file of any block or item, though another has a field of its name', function (): void {
        $blocks = fn (): array => [TextInput::make('title'), Builder::make('lines')->blocks([
            Block::make('text')->schema([TextInput::make('value')]),
            Block::make('code')->schema([TextInput::make('value')->password()]),
            Block::make('note')->schema([TextInput::make('value')]),
        ])];
        ($this->serve)($blocks);
        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.ExpenseResource::class.':edit:save'][0]->message)->toContain('its form asks for a secret')->toContain('lines.value');

        ($this->serve)($blocks, ['accept_secrets' => ['lines.value']]);
        $lines = [['type' => 'text', 'data' => ['value' => 'open']], ['type' => 'code', 'data' => ['value' => 'hunter2']]];

        // Taken the first time, and no list takes the place of a secret that is there.
        foreach ([false, true] as $isThere) {
            expect(($this->save)(['title' => 'Bus', 'lines' => $lines])->isError)->toBe($isThere)
                ->and(json_encode(($this->trail)()))->not->toContain('hunter2')
                ->and($this->expense->refresh()->lines)->toEqual($lines);
        }

        // Each item has the field its own answer brings.
        Storage::fake('receipts');
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('kind'),
            Group::make(fn (Get $get): array => [$get('kind') === 'file' ? FileUpload::make('value')->disk('receipts') : TextInput::make('value')]),
        ])]);
        $this->expense->update(['lines' => $lines = [['kind' => 'file', 'value' => 'mine.pdf'], ['kind' => 'text', 'value' => 'open']]]);
        expect(($this->save)(['lines' => [['kind' => 'text', 'value' => 'shut']]])->structured['errors'] ?? [])->toHaveKey('lines')
            ->and($this->expense->refresh()->lines)->toBe($lines);
    });

    it('takes no value whose name is a secret\'s and that no person fills, though the list is sent as it was', function (Closure $field): void {
        config()->set('mcp-bridge.security.withhold', ['pin']);
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->schema([TextInput::make('name'), $field()])]);
        $this->expense->update(['lines' => $lines = [['name' => 'Pen', 'pin' => 'hunter2']]]);

        expect(($this->save)(['title' => 'Bus', 'lines' => $lines])->structured['errors'] ?? [])->toHaveKey('lines.0.pin')
            ->and(json_encode(($this->trail)()))->toContain('Pen')->not->toContain('hunter2')
            ->and($this->expense->refresh()->lines)->toBe($lines);
    })->with([
        'Hidden' => [fn (): Component => Hidden::make('pin')],
        'not in the form' => [fn (): Component => Group::make(fn (Get $get): array => $get('name') === 'Card' ? [TextInput::make('pin')] : [])],
    ]);

    it('holds what is under a withheld name for a secret, unless its entry takes it', function (): void {
        ($this->serve)($form = fn (): array => [TextInput::make('title'), Section::make()->statePath('meta')->schema([TextInput::make('note')])]);
        $this->mcpTool('filament_save_expense');
        // Named since the manifest was built, it is refused when it is sent.
        config()->set('mcp-bridge.security.withhold', ['meta']);

        expect(($this->save)(['meta' => ['note' => 'hunter2']])->structured['errors'] ?? [])->toHaveKey('meta.note')
            ->and(json_encode(($this->trail)()))->not->toContain('hunter2')
            ->and(app(ManifestCompiler::class)->compile()->refusals['filament:'.ExpenseResource::class.':edit:save'][0]->message)->toContain('meta.note: security.withhold names it');

        ($this->serve)($form, ['accept_secrets' => ['meta.note']]);
        expect(($this->save)(['meta' => ['note' => 'hunter2']])->isError)->toBeFalse()
            ->and($this->expense->refresh()->meta['note'])->toBe('hunter2')
            ->and(json_encode(($this->trail)()))->not->toContain('hunter2');
    });

    it('takes a list whose new item shows a file or a secret nobody sent', function (Closure $field): void {
        Storage::fake('receipts');
        ($this->serve)(itemBringsIn($field));

        expect(($this->save)(['lines' => [['kind' => 'none'], ['kind' => 'bring']]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe([['kind' => 'none'], ['kind' => 'bring', 'held' => null]])
            // The next list would drop what that one holds by then.
            ->and(($this->save)(['lines' => [['kind' => 'bring']]])->structured['errors'] ?? [])->toHaveKey('lines');
    })->with([
        'a file' => [fn (): Component => FileUpload::make('held')->disk('receipts')],
        'a secret' => [fn (): Component => TextInput::make('held')->password()],
    ]);

    it('takes a secret its entry accepts, and leaves none in the trail', function (): void {
        ($this->serve)(bringsIn(TextInput::make('pin')->password()), ['accept_secrets' => ['meta.pin']]);

        expect(($this->save)(['title' => 'Bring', 'meta' => ['pin' => 'secret123']])->isError)->toBeFalse()
            ->and($this->expense->refresh()->meta)->toBe(['pin' => 'secret123'])
            ->and(json_encode(($this->trail)()))->not->toContain('secret123');

        ($this->serve)(fn (): array => [Builder::make('lines')->blocks([Block::make('fare')->schema([TextInput::make('pin')->password()])])], ['accept_secrets' => ['lines.pin']]);

        expect(($this->save)(['lines' => [['type' => 'fare', 'data' => ['pin' => 'secret456']]]])->isError)->toBeFalse()
            ->and(json_encode(($this->trail)()))->not->toContain('secret456');
    });

    it('is not lost with a list that would take the place of the item that has it', function (Closure $field, string $says): void {
        ($this->serve)(itemBringsIn($field));
        $lines = [['kind' => 'bring', 'held' => 'mine.pdf'], ['kind' => 'none']];
        $this->expense->update(['lines' => $lines]);

        expect(($this->save)(['lines' => [['kind' => 'none']]])->structured['errors']['lines'][0] ?? '')->toContain($says)
            ->and(($this->save)(['title' => 'Bus'])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe($lines);
    })->with([
        'a file' => [fn (): FileUpload => FileUpload::make('held')->disk('local'), 'holds a file'],
        'a secret' => [fn (): TextInput => TextInput::make('held')->password(), 'is a secret'],
    ]);

    it('is taken by a form built for its record too', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), Group::make(fn (Get $get): array => $get('title') === 'Bring' ? [TextInput::make('answer')] : [])]);

        expect(($this->adjust)(['title' => 'Bring', 'answer' => '4A'])->isError)->toBeFalse()
            ->and($this->expense->refresh()->answer)->toBe('4A')
            ->and(($this->adjust)(['title' => 'Other', 'answer' => 'secret123'])->structured['errors'] ?? [])->toHaveKey('data.answer')
            ->and(json_encode(($this->trail)()))->not->toContain('secret123')
            ->and($this->expense->refresh()->answer)->toBe('4A');
    });

    it('is refused before anybody is asked to agree to it', function (): void {
        ($this->serve)(bringsIn(TextInput::make('pin')->password()), ['confirm' => true]);
        $asked = ($this->save)(['title' => 'Bring', 'meta' => ['pin' => 'secret123']]);

        expect($asked->structured['errors'] ?? [])->toHaveKey('meta.pin')
            ->and(json_encode(($this->trail)()))->not->toContain('secret123');
    });

    it('is not taken when withhold_input names it', function (): void {
        ($this->serve)(bringsIn(TextInput::make('seat')), ['withhold_input' => ['meta.seat', 'lines.seat']]);

        expect(($this->save)(['title' => 'Bring', 'meta' => ['seat' => '4A']])->structured['errors'] ?? [])->toHaveKey('meta.seat');

        ($this->serve)(itemBringsIn(fn (): TextInput => TextInput::make('seat')), ['withhold_input' => ['lines.seat']]);

        expect(($this->save)(['lines' => [['kind' => 'bring', 'seat' => '4A']]])->isError)->toBeTrue();
    });
});

describe('a field filled from the signed-in person', function (): void {
    beforeEach(function (): void {
        config()->set('mcp-bridge.security.fill_from_auth', ['meta.owner', 'lines.*.owner']);
        $this->form = fn (): array => [
            TextInput::make('title'),
            Group::make([TextInput::make('note'), TextInput::make('owner')])->statePath('meta'),
            Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('owner')]),
        ];
        ($this->serve)($this->form);
        $this->expense->update(['meta' => ['note' => 'Late', 'owner' => '2'], 'lines' => [['name' => 'Pen', 'owner' => '2']]]);
    });

    it('stays as a record has it, in a group and in a list', function (): void {
        $refused = ($this->adjust)(['meta' => ['owner' => 99]]);
        $kept = ($this->save)(['meta' => ['owner' => 99, 'note' => 'Paid']]);

        expect($refused->structured['errors'] ?? [])->toHaveKey('data.meta.owner')
            ->and($kept->isError)->toBeFalse($kept->text)
            ->and($this->expense->refresh()->meta)->toEqual(['note' => 'Paid', 'owner' => '2']);

        foreach ([[['name' => 'Ink', 'owner' => 99]], [['name' => 'Ink']], []] as $lines) {
            expect(($this->save)(['lines' => $lines])->structured['errors'] ?? [])->toHaveKey('lines')
                ->and(($this->adjust)(['lines' => $lines])->structured['errors'] ?? [])->toHaveKey('data.lines');
        }

        expect($this->expense->refresh()->lines)->toBe([['name' => 'Pen', 'owner' => '2']]);
    });

    it('is not offered where a list holds it on a record, nor the list with it', function (): void {
        $offered = fn (string $tool): array => array_keys(array_filter($this->mcpTool($tool)->input->fields, fn (Field $field): bool => ! $field->hidden && str_starts_with($field->path, 'lines')));

        expect($offered('filament_save_expense'))->toBe([])
            ->and($offered('filament_create_expense'))->toBe(['lines', 'lines.*.name']);
    });

    it('stays as a record has it where the items of a list hold it as a key', function (): void {
        config()->set('mcp-bridge.security.fill_from_auth', ['lines.*.tags.owner']);
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->schema([TextInput::make('name'), KeyValue::make('tags')])]);
        $this->expense->update(['lines' => $lines = [['name' => 'Pen', 'tags' => ['owner' => '2', 'colour' => 'red']]]]);

        $sent = ['lines' => [['name' => 'Pen', 'tags' => ['colour' => 'blue']]]];

        expect(array_filter($this->mcpTool('filament_save_expense')->input->fields, fn (Field $field): bool => ! $field->hidden && str_starts_with($field->path, 'lines')))->toBe([])
            ->and(($this->save)($sent)->structured['errors'] ?? [])->toHaveKey('lines')
            ->and(($this->adjust)($sent)->structured['errors'] ?? [])->toHaveKey('data.lines')
            ->and($this->expense->refresh()->lines)->toBe($lines);
    });

    it('is the person\'s own where a record is made, in every item of a list', function (): void {
        $made = ($this->create)(['title' => 'Bus', 'meta' => ['owner' => 99], 'lines' => [['name' => 'Ink', 'owner' => 99], ['name' => 'Cap']]]);

        expect($made->isError)->toBeFalse($made->text)
            ->and(Expense::query()->latest('id')->first())
            ->meta->toEqual(['note' => null, 'owner' => $this->agent->id])
            ->lines->toEqual([['name' => 'Ink', 'owner' => $this->agent->id], ['name' => 'Cap', 'owner' => $this->agent->id]]);
    });

    it('is the person\'s own in the items a new record starts with', function (): void {
        // Left out, or sent as nothing by a client that sends every input.
        foreach ([[], ['lines' => null], ['lines' => '']] as $sent) {
            $made = ($this->create)(['title' => 'Bus', ...$sent]);

            expect($made->isError)->toBeFalse($made->text)
                ->and(Expense::query()->latest('id')->first()->lines)->toEqual([['name' => null, 'owner' => $this->agent->id]]);
        }
    });

    it('is the person\'s own in items sent as a new record starts with them', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->default([['name' => 'Pen']])->schema([TextInput::make('name'), TextInput::make('owner')])]);

        $made = ($this->create)(['title' => 'Bus', 'lines' => [['name' => 'Pen']]]);

        expect($made->isError)->toBeFalse($made->text)
            ->and(Expense::query()->latest('id')->first()->lines)->toEqual([['name' => 'Pen', 'owner' => $this->agent->id]]);
    });
});

it('offers the rest of a group with a label of its own that withhold_input names one field of', function (): void {
    ($this->serve)(fn (): array => [Fieldset::make('Details')->statePath('meta')->schema([TextInput::make('note'), TextInput::make('seat')])], ['withhold_input' => ['meta.seat']]);
    $this->expense->update(['meta' => ['note' => 'Late', 'seat' => '4A']]);
    $input = $this->mcpTool('filament_save_expense')->input;

    expect($input->get('meta')?->hidden)->not->toBeTrue()
        ->and($input->get('meta.note')?->hidden)->toBeFalse()
        ->and($input->get('meta.seat')?->hidden)->toBeTrue()
        ->and(($this->save)(['meta' => ['note' => 'Paid']])->isError)->toBeFalse()
        ->and($this->expense->refresh()->meta)->toBe(['note' => 'Paid', 'seat' => '4A']);
});

it('takes a list of keys and values, but none that is filled from the signed-in person', function (): void {
    config()->set('mcp-bridge.security.fill_from_auth', ['meta.owner']);
    ($this->serve)(fn (): array => [TextInput::make('title'), KeyValue::make('meta')]);

    // However Filament takes one: by key, as rows, or as the text of either.
    foreach ([['owner' => 99], [['key' => 'owner', 'value' => 99]], '{"owner":99}'] as $sent) {
        expect(($this->save)(['meta' => $sent])->structured['errors'] ?? [])->toHaveKey('meta');
    }

    expect(($this->save)(['meta' => ['colour' => 'red']])->isError)->toBeFalse()
        ->and($this->expense->refresh()->meta)->toBe(['colour' => 'red']);

    $this->expense->update(['meta' => ['owner' => '2', 'colour' => 'red']]);

    // Whose the record is stays with it, though the list that is sent takes the place of the saved one.
    expect(($this->save)(['meta' => ['colour' => 'blue']])->isError)->toBeFalse()
        ->and($this->expense->refresh()->meta)->toEqual(['owner' => '2', 'colour' => 'blue']);

    foreach ([null, '', [], '{}'] as $none) {
        $this->expense->update(['meta' => ['owner' => '2', 'colour' => 'red']]);

        expect(($this->save)(['meta' => $none])->isError)->toBeFalse()
            ->and($this->expense->refresh()->meta)->toBe(['owner' => '2']);
    }

    // What is no such list would empty it by the way.
    foreach (['hunter2', '"hunter2"', 5] as $text) {
        $this->expense->update(['meta' => $meta = ['owner' => '2', 'colour' => 'red']]);

        expect(($this->save)(['meta' => $text])->structured['errors'] ?? [])->toHaveKey('meta')
            ->and($this->expense->refresh()->meta)->toBe($meta)
            ->and(($this->trail)()['meta'])->toBe('[redacted]');
    }
});

it('fills a list of keys and values from the signed-in person where a record is made', function (): void {
    config()->set('mcp-bridge.security.fill_from_auth', ['meta.owner', 'lines.*.tags.owner']);
    ($this->serve)(fn (): array => [
        TextInput::make('title'),
        KeyValue::make('meta')->default(['owner' => null, 'colour' => 'red']),
        Repeater::make('lines')->defaultItems(0)->schema([TextInput::make('name'), KeyValue::make('tags')]),
    ]);

    foreach ([
        [[], ['colour' => 'red', 'owner' => $this->agent->id]],
        [['meta' => ['colour' => 'blue']], ['colour' => 'blue', 'owner' => $this->agent->id]],
        [['meta' => null], ['owner' => $this->agent->id]],
    ] as [$sent, $meta]) {
        $made = ($this->create)(['title' => 'Bus', 'lines' => [['name' => 'Pen']], ...$sent]);

        expect($made->isError)->toBeFalse($made->text)
            ->and(Expense::query()->latest('id')->first())
            ->meta->toEqual($meta)
            ->lines->toEqual([['name' => 'Pen', 'tags' => ['owner' => $this->agent->id]]]);
    }

    expect(($this->create)(['title' => 'Bus', 'meta' => ['owner' => 99]])->structured['errors'] ?? [])->toHaveKey('meta');
});

it('takes a list of keys and values that is closed back as it was read', function (): void {
    ($this->serve)(fn (): array => [
        TextInput::make('title'),
        KeyValue::make('meta')->disabled()->dehydrated(),
        Repeater::make('lines')->schema([TextInput::make('name'), KeyValue::make('tags')->disabled()->dehydrated()]),
    ]);
    $this->expense->update(['lines' => [['name' => 'Pen', 'tags' => ['colour' => 'red']]]]);

    $kept = ($this->save)(['title' => 'Bus', 'meta' => ['note' => 'Late'], 'lines' => [['name' => 'Ink', 'tags' => ['colour' => 'red']]]]);

    expect($kept->isError)->toBeFalse($kept->text)
        ->and($this->expense->refresh())
        ->meta->toBe(['note' => 'Late'])
        ->lines->toBe([['name' => 'Ink', 'tags' => ['colour' => 'red']]])
        // As the text of it as well.
        ->and(($this->save)(['meta' => '{"note":"Late"}', 'lines' => [['name' => 'Cap', 'tags' => '{"colour":"red"}']]])->structured['errors'] ?? [])->toBe([])
        ->and($this->expense->refresh())
        ->meta->toBe(['note' => 'Late'])
        ->lines->toBe([['name' => 'Cap', 'tags' => ['colour' => 'red']]])
        ->and(($this->save)(['meta' => ['note' => 'Paid']])->structured['errors'] ?? [])->toHaveKey('meta');

    $this->expense->update(['meta' => null, 'lines' => [['name' => 'Pen', 'tags' => null]]]);

    expect(($this->save)(['title' => 'Bus', 'meta' => null, 'lines' => [['name' => 'Ink', 'tags' => null]]])->structured['errors'] ?? [])->toBe([]);
});

it('says no choice of a field no agent fills', function (): void {
    ($this->serve)(fn (): array => [TextInput::make('title'), Select::make('answer')->required()->options(fn (): array => ['user42' => 'Private Person'])], ['withhold_input' => ['answer']]);

    foreach ([['title' => 'Bus'], ['answer' => 'user42x']] as $sent) {
        $refused = ($this->save)($sent);

        expect($refused->structured['errors'] ?? [])->toHaveKey('answer')
            ->and($refused->text)->not->toContain('Private Person');
    }
});

describe('what options_for answers', function (): void {
    it('is nothing for a field nobody could choose in', function (Closure $around, string $name): void {
        $people = fn (string $field): Select => Select::make($field)->options(fn (): array => ['user42' => 'Private Person']);
        ($this->serve)(fn (): array => [TextInput::make('title'), $people('answer'), ...$around($people)]);
        $this->expense->update(['lines' => [['answer' => null]]]);

        $asked = ($this->save)(['options_for' => $name]);
        $own = ($this->save)(['options_for' => 'answer']);

        expect($asked->text)->not->toContain('user42')->not->toContain('Private Person')
            ->and($own->text)->toContain('user42');
    })->with([
        'in a hidden section' => [fn (Closure $people): array => [Section::make()->visible(fn (): bool => false)->schema([$people('receipt')])], 'receipt'],
        'in a hidden list' => [fn (Closure $people): array => [Repeater::make('lines')->visible(fn (): bool => false)->schema([$people('answer')])], 'lines.*.answer'],
        'in a list that is closed' => [fn (Closure $people): array => [Repeater::make('lines')->disabled(fn (): bool => true)->schema([$people('answer')])], 'lines.*.answer'],
        'disabled for every record' => [fn (Closure $people): array => [$people('receipt')->disabled()], 'receipt'],
        'disabled for this one' => [fn (Closure $people): array => [$people('receipt')->disabled(fn (): bool => true)], 'receipt'],
    ]);
});

it('searches the choices of a field in each item of a list', function (): void {
    ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
        TextInput::make('city'),
        Select::make('stop')->searchable()
            ->getSearchResultsUsing(fn (string $search, Get $get): array => array_filter(['a' => "{$get('city')} Airport", 'c' => "{$get('city')} Centre"], fn (string $label): bool => str_contains($label, $search)))
            ->getOptionLabelUsing(fn (?string $value): ?string => $value),
    ])]);

    $found = ($this->save)(['lines' => [['city' => 'Cairo'], ['city' => 'Giza']], 'options_for' => 'lines.*.stop', 'search' => 'Centre']);

    expect($found->structured['data']['items'] ?? $found->text)->toBe([
        ['path' => 'lines.0.stop', 'options' => [['value' => 'c', 'label' => 'Cairo Centre']]],
        ['path' => 'lines.1.stop', 'options' => [['value' => 'c', 'label' => 'Giza Centre']]],
    ]);
});

describe('what no agent fills in a list\'s items', function (): void {
    beforeEach(function (): void {
        $this->lines = [['key' => 'k1', 'name' => 'book', 'price' => 5], ['key' => 'k2', 'name' => 'pen', 'price' => 1]];
        $this->item = fn (): array => [Hidden::make('key'), TextInput::make('name'), TextInput::make('price')->disabled()->dehydrated()];
        $this->shapes = [
            [fn (): array => [Repeater::make('lines')->schema(($this->item)())], fn (array $items): array => $items],
            [fn (): array => [Builder::make('lines')->blocks([Block::make('fare')->schema(($this->item)())])], fn (array $items): array => array_map(fn (array $item): array => ['type' => 'fare', 'data' => $item], $items)],
            [fn (): array => [Repeater::make('lines')->schema([TextInput::make('part'), Repeater::make('of')->schema(($this->item)())])], fn (array $items): array => [['part' => 'A', 'of' => $items]]],
        ];
    });

    it('is never moved to another, joined with another\'s or given twice', function (): void {
        [$book, $pen] = $this->lines;

        foreach ($this->shapes as [$form, $as]) {
            ($this->serve)($form);
            $this->expense->update(['lines' => $as($this->lines)]);

            foreach ([
                [[...$book, 'price' => 1], [...$pen, 'price' => 5]],
                [[...$book, 'price' => 1], [...$pen, 'key' => 'k1']],
                [$book, [...$book, 'name' => 'copy']],
                [$book, $pen, ['name' => 'new', 'price' => 5]],
            ] as $lines) {
                expect(($this->save)(['lines' => $as($lines)])->isError)->toBeTrue()
                    ->and($this->expense->refresh()->lines)->toEqual($as($this->lines));
            }
        }
    });

    it('goes with its item when one is renamed, moved, dropped or added', function (): void {
        [$book, $pen] = $this->lines;

        foreach ($this->shapes as [$form, $as]) {
            ($this->serve)($form);

            foreach ([
                [[$pen, [...$book, 'name' => 'atlas']], [$pen, [...$book, 'name' => 'atlas']]],
                [[$pen], [$pen]],
                [[['name' => 'new'], $book, $pen], [['key' => null, 'name' => 'new', 'price' => null], $book, $pen]],
                // Sent as the text of a number, it is still the number that is kept.
                [[[...$book, 'price' => '5'], $pen], [$book, $pen]],
            ] as [$lines, $saved]) {
                $this->expense->update(['lines' => $as($this->lines)]);
                $result = ($this->save)(['lines' => $as($lines)]);

                expect($result->isError)->toBeFalse($result->text)
                    ->and($this->expense->refresh()->lines)->toBe($as($saved));
            }
        }
    });

    it('is known in a list of lists whose first list was dropped', function (): void {
        ($this->serve)($this->shapes[2][0]);
        $this->expense->update(['lines' => [['part' => 'A', 'of' => [$this->lines[0]]], ['part' => 'B', 'of' => [$this->lines[1]]]]]);

        $result = ($this->save)(['lines' => [['part' => 'B2', 'of' => [$this->lines[1]]]]]);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->lines)->toBe([['part' => 'B2', 'of' => [$this->lines[1]]]])
            ->and(($this->save)(['lines' => [['part' => 'B2', 'of' => [$this->lines[0]]]]])->isError)->toBeTrue();
    });

    it('is not worked out again for an item that comes back as it was', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'),
            TextInput::make('name')->afterStateUpdated(fn (Set $set) => $set('price', 100)),
            TextInput::make('price')->disabled()->dehydrated(),
        ])]);
        $this->expense->update(['lines' => $this->lines]);
        [$book, $pen] = $this->lines;

        expect(($this->save)(['lines' => [$book, [...$pen, 'name' => 'ink']]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe([$book, [...$pen, 'name' => 'ink', 'price' => 100]])
            // Not sent, it is still the hook's: what the item had is not put over it.
            ->and(($this->save)(['lines' => [$book, ['key' => 'k2', 'name' => 'nib']]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe([$book, [...$pen, 'name' => 'nib', 'price' => 100]]);
    });

    it('goes with an item sent as it was read, or with what no new one could have', function (): void {
        ($this->serve)($this->shapes[0][0]);
        [$book, $pen] = [$this->lines[0], [...$this->lines[1], 'price' => 5]];

        foreach ([
            [[['name' => 'pen', 'price' => 5]], [$pen]],
            [[['name' => 'pen']], [$pen]],
            [[['name' => 'ink'], ['name' => 'pen'], ['name' => 'book']], [['key' => null, 'name' => 'ink', 'price' => null], $pen, $book]],
            [[['key' => 'k2', 'name' => 'nib']], [[...$pen, 'name' => 'nib']]],
            // The price of both says nothing of which it is.
            [[['name' => 'ink', 'price' => 5]], null],
        ] as [$lines, $saved]) {
            $this->expense->update(['lines' => [$book, $pen]]);
            $result = ($this->save)(['lines' => $lines]);

            expect($result->isError)->toBe($saved === null, $result->text)
                ->and($this->expense->refresh()->lines)->toBe($saved ?? [$book, $pen]);
        }
    });

    it('is what the item had closed, whatever the answers would open', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'),
            TextInput::make('name'),
            TextInput::make('rate')->disabled(fn (?string $state): bool => $state === 'locked')->dehydrated(),
        ])]);
        $this->expense->update(['lines' => [['key' => 'k1', 'name' => 'Pen', 'rate' => 'locked']]]);

        expect(($this->save)(['lines' => [['key' => 'k1', 'name' => 'Ink']]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe([['key' => 'k1', 'name' => 'Ink', 'rate' => 'locked']])
            ->and(($this->save)(['lines' => [['key' => 'k1', 'name' => 'Ink', 'rate' => 'mine']]])->structured['errors'] ?? [])->toHaveKey('lines.0.rate')
            ->and($this->expense->refresh()->lines)->toBe([['key' => 'k1', 'name' => 'Ink', 'rate' => 'locked']]);
    });

    it('brings in the fields it decides on', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('kind')->disabled()->dehydrated(),
            TextInput::make('name'),
            Group::make(fn (Get $get): array => $get('kind') === 'trip' ? [TextInput::make('stop')] : []),
        ])]);
        $this->expense->update(['lines' => [['kind' => 'trip', 'name' => 'Bus', 'stop' => 'Giza'], ['kind' => 'meal', 'name' => 'Tea']]]);

        $result = ($this->save)(['lines' => [['kind' => 'trip', 'name' => 'Bus', 'stop' => 'Cairo'], ['kind' => 'meal', 'name' => 'Tea']]]);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->lines)->toEqual([['kind' => 'trip', 'name' => 'Bus', 'stop' => 'Cairo'], ['kind' => 'meal', 'name' => 'Tea']])
            ->and(($this->save)(['lines' => [['kind' => 'meal', 'name' => 'Tea', 'stop' => 'Cairo']]])->isError)->toBeTrue();
    });

    it('opens the fields it decides on to be changed', function (Closure $stop): void {
        foreach ([
            [fn (array $schema): Component => Repeater::make('lines')->schema($schema), fn (array $items): array => $items, ['stop' => 'Giza']],
            [fn (array $schema): Component => Builder::make('lines')->blocks([Block::make('fare')->schema($schema)]), fn (array $items): array => array_map(fn (array $item): array => ['type' => 'fare', 'data' => $item], $items), []],
        ] as [$list, $as, $had]) {
            ($this->serve)(fn (): array => [$list([TextInput::make('kind')->disabled()->dehydrated(), TextInput::make('name'), $stop()])]);
            $meal = ['kind' => 'meal', 'name' => 'Tea'];
            $this->expense->update(['lines' => $as([['kind' => 'trip', 'name' => 'Bus', ...$had], $meal])]);

            $result = ($this->save)(['lines' => $as([['kind' => 'trip', 'name' => 'Express', 'stop' => 'Cairo'], $meal])]);
            $saved = array_map(fn (array $item): array => array_filter($item['data'] ?? $item), $this->expense->refresh()->lines);

            expect($result->isError)->toBeFalse($result->text)
                ->and($saved[0])->toEqual(['kind' => 'trip', 'name' => 'Express', 'stop' => 'Cairo'])
                // Closed for that kind, it is nobody's to fill.
                ->and(($this->save)(['lines' => $as([['kind' => 'trip', 'name' => 'Express', 'stop' => 'Cairo'], [...$meal, 'stop' => 'Luxor']])])->isError)->toBeTrue();
        }
    })->with([
        'one it shows' => [fn (): Component => TextInput::make('stop')->visible(fn (Get $get): bool => $get('kind') === 'trip')],
        'one it does not disable' => [fn (): Component => TextInput::make('stop')->disabled(fn (Get $get): bool => $get('kind') !== 'trip')],
        'one it brings in with an answer' => [fn (): Component => Group::make(fn (Get $get): array => $get('kind') === 'trip' && $get('name') === 'Express' ? [TextInput::make('stop')] : [])],
    ]);

    it('is not guessed inside a group either, where the item cannot be told', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('price')->disabled()->dehydrated(),
            Group::make([TextInput::make('note'), TextInput::make('held')->disabled()->dehydrated()])->statePath('more'),
        ])]);
        $line = fn (string $note, ?string $held): array => ['price' => 5, 'more' => ['note' => $note, 'held' => $held]];

        foreach ([
            [['c'], null],
            [['c', 'd'], null],
            // One that is told leaves the other for the one that is not, whichever comes first.
            [['a', 'c'], [$line('a', 'one'), $line('c', 'two')]],
            [['c', 'a'], [$line('c', 'two'), $line('a', 'one')]],
            [['b', 'c'], [$line('b', 'two'), $line('c', 'one')]],
        ] as [$notes, $saved]) {
            $this->expense->update(['lines' => $lines = [$line('a', 'one'), $line('b', 'two')]]);
            $result = ($this->save)(['lines' => array_map(fn (string $note): array => ['price' => 5, 'more' => ['note' => $note]], $notes)]);

            expect($result->structured['errors']['lines'][0] ?? '')->toContain($saved === null ? '[more.held]' : '')
                ->and($result->isError)->toBe($saved === null, $result->text)
                ->and($this->expense->refresh()->lines)->toEqual($saved ?? $lines);
        }
    });

    it('goes with each of two that read the same, but with neither where one is gone', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name'), TextInput::make('kind'), TextInput::make('price')->disabled()->dehydrated()])]);
        $this->expense->update(['lines' => $lines = [
            ['key' => 'k1', 'name' => 'Pen', 'kind' => 'blue', 'price' => 5],
            ['key' => 'k2', 'name' => 'Cap', 'kind' => 'red', 'price' => 5],
            ['key' => 'k3', 'name' => 'Hat', 'kind' => null, 'price' => 7],
            ['key' => 'k4', 'name' => 'Hat', 'kind' => null, 'price' => 7],
        ]]);
        $hat = ['name' => 'Hat', 'price' => 7];
        // As it was read, the second is the first, and leaves the other for the one that is changed.
        $sent = [['name' => 'Ink', 'kind' => 'blue', 'price' => 5], ['name' => 'Pen', 'kind' => 'blue', 'price' => 5], $hat];

        expect(($this->save)(['lines' => $sent])->structured['errors'] ?? [])->toHaveKey('lines')
            ->and($this->expense->refresh()->lines)->toBe($lines)
            ->and(($this->save)(['lines' => [...$sent, $hat]])->structured['errors'] ?? [])->toBe([])
            ->and(array_column($this->expense->refresh()->lines, 'key'))->toBe(['k2', 'k1', 'k3', 'k4']);
    });

    it('is compared as what it is', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('answer'), Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name')])]);
        $this->expense->update(['answer' => '9007199254740992', 'lines' => [['key' => true, 'name' => 'book']]]);

        expect(($this->save)(['lines' => [['key' => 'other', 'name' => 'book']]])->isError)->toBeTrue()
            ->and(($this->save)(['lines' => [['key' => 1, 'name' => 'atlas']]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe([['key' => true, 'name' => 'atlas']])
            ->and(($this->save)(['answer' => 9007199254740993])->isError)->toBeFalse()
            ->and($this->expense->refresh()->answer)->toBe('9007199254740993')
            ->and(($this->save)(['answer' => 9007199254740992.0])->isError)->toBeFalse()
            ->and($this->expense->refresh()->answer)->not->toBe('9007199254740993');
    });

    it('is refused beside a block\'s type and its data', function (): void {
        ($this->serve)($this->shapes[1][0]);

        $result = ($this->save)(['lines' => [['type' => 'fare', 'private' => 'oops', 'data' => ['name' => 'Test']]]]);

        expect($result->structured['errors']['lines'][0] ?? '')->toContain('[private]')
            ->and($this->expense->refresh()->lines)->toBe([]);
    });
});

describe('a list sent', function (): void {
    it('is never nothing by the way, only an empty list', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->schema([TextInput::make('name')])]);
        $this->expense->update(['lines' => [['name' => 'Pen']]]);

        foreach ([null, ''] as $nothing) {
            expect(($this->save)(['title' => 'Bus', 'lines' => $nothing])->structured['errors'] ?? [])->toHaveKey('lines');
        }

        // An item nobody filled is one all the same.
        $this->expense->update(['lines' => [['name' => null]]]);
        expect(($this->save)(['title' => 'Bus', 'lines' => null])->structured['errors'] ?? [])->toHaveKey('lines')
            // But the blank one a new record starts with is nobody's yet.
            ->and(($this->create)(['title' => 'Bus', 'lines' => null])->isError)->toBeFalse();
        $this->expense->update(['lines' => [['name' => 'Pen']]]);

        expect($this->expense->refresh()->only('title', 'lines'))->toBe(['title' => 'Taxi', 'lines' => [['name' => 'Pen']]])
            ->and(($this->save)(['lines' => []])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe([])
            // A client that sends nothing for every input it was given none for.
            ->and(($this->save)(['title' => 'Bus', 'lines' => null])->isError)->toBeFalse()
            ->and($this->expense->refresh()->title)->toBe('Bus');
    });

    it('is refused for its shape beside every other answer that is, before any hook', function (bool $confirms): void {
        ($this->serve)(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn () => Expense::query()->where('title', 'Old')->delete()),
            Repeater::make('lines')->schema([TextInput::make('name'), Repeater::make('parts')->schema([TextInput::make('name')])]),
        ], ['confirm' => $confirms]);
        $this->expense->update(['lines' => [['name' => 'Pen', 'parts' => []]]]);
        Expense::query()->create(['title' => 'Old']);

        foreach ([['lines' => null], ['lines' => 'none'], ['lines' => [['name' => 'Ink', 'parts' => 'none']]]] as $sent) {
            $refused = ($this->adjust)(['title' => 'Bus', ...$sent, 'secrt' => 'hunter2']);

            expect(array_map(fn (string $path): string => explode('.', $path)[1], array_keys($refused->structured['errors'] ?? [])))->toEqualCanonicalizing(['lines', 'secrt'])
                ->and(($this->trail)()['data']['secrt'])->toBe('[redacted]')
                ->and(Expense::query()->where('title', 'Old')->count())->toBe(1);
        }
    })->with(['when it runs' => false, 'when it is asked for' => true]);

    it('is refused where it is no list, or a block of it has no type, with nothing of it in the trail', function (array $form, mixed $lines): void {
        ($this->serve)(fn (): array => [TextInput::make('title')->afterStateUpdated(fn () => Expense::query()->where('title', 'Old')->delete()), ...$form]);
        Expense::query()->create(['title' => 'Old']);

        $refused = ($this->adjust)(['title' => 'Bus', 'lines' => $lines, 'secrt' => 'hunter2']);

        expect(array_keys($refused->structured['errors'] ?? []))->toEqualCanonicalizing(['data.lines', 'data.secrt'])
            ->and(json_encode(($this->trail)()))->not->toContain('hunter2')
            ->and(Expense::query()->where('title', 'Old')->count())->toBe(1);
    })->with([
        'a map of objects' => [fn (): array => [Repeater::make('lines')->schema([TextInput::make('name')])], ['apple' => ['name' => 'Pen', 'secrt' => 'hunter2']]],
        'a map of blocks' => [fn (): array => [Builder::make('lines')->blocks([Block::make('fare')->schema([TextInput::make('name')])])], ['apple' => ['type' => 'fare', 'data' => ['secrt' => 'hunter2']]]],
        'a type that is a list' => [fn (): array => [Builder::make('lines')->blocks([Block::make('fare')->schema([TextInput::make('name')])])], [['type' => ['fare'], 'data' => ['name' => 'hunter2']]]],
        'a type that is a number' => [fn (): array => [Builder::make('lines')->blocks([Block::make('fare')->schema([TextInput::make('name')])])], [['type' => 1, 'data' => ['name' => 'hunter2']]]],
    ]);

    it('is kept out of the trail where it is refused before anybody looks into it', function (Closure $list, array $settings): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), $list()], $settings);
        $this->expense->update(['lines' => [['name' => 'Pen']]]);

        foreach ([($this->save)(['lines' => $lines = [['name' => 'Ink', 'secrt' => 'hunter2']]]), ($this->adjust)(['lines' => $lines])] as $refused) {
            expect($refused->isError)->toBeTrue()
                ->and(json_encode(($this->trail)()))->not->toContain('hunter2');
        }
    })->with([
        'one that is closed' => [fn (): Component => Repeater::make('lines')->schema([TextInput::make('name')])->disabled(fn (Get $get): bool => $get('title') === 'Taxi')->dehydrated(), []],
        'one that is not shown' => [fn (): Component => Repeater::make('lines')->schema([TextInput::make('name')])->visible(fn (Get $get): bool => $get('title') !== 'Taxi'), []],
        'one whose items hold a field withhold_input names' => [fn (): Component => Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('seat')]), ['withhold_input' => ['lines.seat']]],
        'one whose items hold a file' => [fn (): Component => Repeater::make('lines')->schema([TextInput::make('name'), FileUpload::make('scan')]), ['withhold_input' => ['lines.*.scan']]],
    ]);

    it('of single values keeps a secret, and a name it does not have, out of the trail', function (array $settings, string $title, array $lines, bool $isTaken): void {
        ($this->serve)(fn (): array => [
            TextInput::make('title'),
            Group::make(fn (Get $get): array => [Repeater::make('lines')->simple(TextInput::make('code')->password($get('title') === 'Bring' || $settings !== []))]),
        ], $settings);

        expect(($this->save)(['title' => $title, 'lines' => $lines])->isError)->toBe(! $isTaken)
            ->and(json_encode(($this->trail)()))->not->toContain('hunter2')
            ->and($this->expense->refresh()->lines)->toBe($isTaken ? ['hunter2'] : []);
    })->with([
        'a secret the entry accepts' => [['accept_secrets' => ['lines.code']], 'Bus', ['hunter2'], true],
        'one keyed by its field' => [['accept_secrets' => ['lines.code']], 'Bus', [['code' => 'hunter2']], true],
        'a secret an answer brings' => [[], 'Bring', ['hunter2'], false],
        'a name beside its field' => [[], 'Bus', [['code' => 'a', 'secrt' => 'hunter2']], false],
        'a name in its place' => [[], 'Bus', [['secrt' => 'hunter2']], false],
    ]);

    it('is refused for a file or a secret a hook brings into its items', function (Closure $field, array $items, array $sent): void {
        Storage::fake('receipts');
        ($this->serve)(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('answer', 'bring')),
            Hidden::make('answer'),
            Repeater::make('lines')->schema([TextInput::make('name'), Group::make(fn (Get $get): array => $get('../../answer') === 'bring' ? [$field()] : [])]),
        ]);
        $this->expense->update(['answer' => 'no', 'lines' => $items]);

        expect(($this->save)(['title' => 'Bus', 'lines' => $sent])->structured['errors'] ?? [])->toHaveKey('lines')
            ->and($this->expense->refresh()->lines)->toBe($items)
            ->and(json_encode(($this->trail)()))->not->toContain('hunter2');
    })->with([
        'a file' => [fn (): Component => FileUpload::make('held')->disk('receipts'), [['name' => 'Pen', 'held' => 'mine.pdf']], [['name' => 'Ink']]],
        'a secret, sent back as it was read' => [fn (): Component => TextInput::make('pin')->password(), [['name' => 'Pen', 'pin' => 'hunter2']], [['name' => 'Pen', 'pin' => 'hunter2']]],
    ]);

    it('is refused with nothing of the rest in the trail that a hook made a secret', function (): void {
        ($this->serve)(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('answer', 'bring')),
            Hidden::make('answer'),
            Repeater::make('lines')->addable(false)->schema([TextInput::make('name')]),
            Section::make()->statePath('meta')->schema(fn (Get $get): array => [TextInput::make('pin')->password($get('answer') === 'bring')]),
        ]);

        expect(($this->save)(['title' => 'Bus', 'lines' => [['name' => 'Pen']], 'meta' => ['pin' => 'hunter2']])->structured['errors'] ?? [])->toHaveKey('lines')
            ->and(json_encode(($this->trail)()))->not->toContain('hunter2');
    });

    it('adds, drops and moves items only where the form lets a person', function (Closure $close, array $refused, array $taken): void {
        foreach ([
            [fn (array $schema): Component => Repeater::make('lines')->schema($schema), fn (array $items): array => $items],
            [fn (array $schema): Component => Builder::make('lines')->blocks([Block::make('fare')->schema($schema)]), fn (array $items): array => array_map(fn (array $item): array => ['type' => 'fare', 'data' => $item], $items)],
        ] as [$list, $as]) {
            ($this->serve)(fn (): array => [$close($list([Hidden::make('key'), TextInput::make('name')]))]);
            $lines = $as([['key' => 'k1', 'name' => 'a'], ['key' => 'k2', 'name' => 'b']]);
            $this->expense->update(['lines' => $lines]);

            expect(($this->save)(['lines' => $as($refused)])->structured['errors'] ?? [])->toHaveKey('lines')
                ->and($this->expense->refresh()->lines)->toBe($lines)
                ->and(($this->save)(['lines' => $as($taken)])->isError)->toBeFalse()
                ->and($this->expense->refresh()->lines)->toBe($as($taken));
        }
    })->with([
        'addable' => [fn (Component $list): Component => $list->addable(false), [['key' => 'k1', 'name' => 'a'], ['key' => 'k2', 'name' => 'b'], ['name' => 'c']], [['key' => 'k2', 'name' => 'c']]],
        'deletable' => [fn (Component $list): Component => $list->deletable(false), [['key' => 'k1', 'name' => 'a']], [['key' => 'k2', 'name' => 'b'], ['key' => 'k1', 'name' => 'c']]],
        'reorderable' => [fn (Component $list): Component => $list->reorderable(false), [['key' => 'k2', 'name' => 'b'], ['key' => 'k1', 'name' => 'a']], [['key' => 'k1', 'name' => 'c'], ['key' => 'k2', 'name' => 'b']]],
    ]);

    it('keeps the order of its items where nobody moves one, whether the values a closure closes are sent or not', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->addable(false)->deletable(false)->reorderable(false)->schema([
            TextInput::make('code')->disabled(fn (?Expense $record): bool => $record !== null)->dehydrated(), TextInput::make('name'),
        ])]);
        $lines = [['code' => 'k1', 'name' => 'a'], ['code' => 'k2', 'name' => 'b'], ['code' => 'k3', 'name' => 'c']];
        $this->expense->update(['lines' => $lines]);
        $without = fn (array $items): array => array_map(fn (array $item): array => Arr::except($item, 'code'), $items);
        $moved = [$lines[1], $lines[0], $lines[2]];

        foreach ([$moved, $without($moved)] as $sent) {
            expect(($this->save)(['lines' => $sent])->structured['errors']['lines'][0] ?? '')->toContain('lets nobody move an item here')
                ->and($this->expense->refresh()->lines)->toBe($lines);
        }

        $changed = array_map(fn (array $item): array => [...$item, 'name' => "new {$item['name']}"], $lines);

        foreach ([$changed, $without($changed)] as $sent) {
            $this->expense->update(['lines' => $lines]);

            expect(($this->save)(['lines' => $sent])->structured['errors'] ?? [])->toBe([])
                ->and($this->expense->refresh()->lines)->toBe($changed);
        }
    });

    it('keeps its blocks and their order where the form lets nobody change them', function (Closure $close, array $refused, array $taken): void {
        ($this->serve)(fn (): array => [$close(Builder::make('lines')->blocks(array_map(fn (string $type): Block => Block::make($type)->schema([TextInput::make('name')]), ['fare', 'meal', 'note'])))]);
        $as = fn (array $types): array => array_map(fn (string $type): array => ['type' => $type, 'data' => ['name' => 'new']], $types);
        $lines = array_map(fn (array $block): array => [...$block, 'data' => ['name' => 'old']], $as(['fare', 'meal', 'fare']));

        foreach ([[$refused, true], [$taken, false]] as [$lists, $isRefused]) {
            foreach ($lists as $types) {
                $this->expense->update(['lines' => $lines]);
                $result = ($this->save)(['lines' => $as($types)]);

                expect($result->isError)->toBe($isRefused, implode(', ', $types).' '.$result->text)
                    ->and($this->expense->refresh()->lines)->toBe($isRefused ? $lines : $as($types));
            }
        }
    })->with([
        'none added' => [fn (Builder $list): Builder => $list->addable(false), [['fare', 'note'], ['meal', 'meal'], ['fare', 'meal', 'fare', 'fare']], [['meal', 'fare'], ['fare', 'meal', 'fare']]],
        'none deleted' => [fn (Builder $list): Builder => $list->deletable(false), [['fare', 'meal', 'note'], ['fare', 'fare']], [['meal', 'fare', 'fare', 'note']]],
        'none added or moved' => [fn (Builder $list): Builder => $list->addable(false)->reorderable(false), [['meal', 'fare', 'fare']], [['meal', 'fare'], ['fare', 'fare']]],
        'none deleted or moved' => [fn (Builder $list): Builder => $list->deletable(false)->reorderable(false), [['meal', 'fare', 'fare']], [['note', 'fare', 'meal', 'note', 'fare']]],
        'only changed' => [fn (Builder $list): Builder => $list->addable(false)->deletable(false)->reorderable(false), [['fare', 'fare', 'meal'], ['fare', 'meal']], [['fare', 'meal', 'fare']]],
    ]);

    it('has its items changed where none can be added or deleted, though a new one would hold the same', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->addable(false)->deletable(false)->schema([
            TextInput::make('name'),
            TextInput::make('cost')->default('15')->disabled()->dehydrated(),
        ])]);
        $this->expense->update(['lines' => [['name' => 'Pen', 'cost' => '15'], ['name' => 'Cap', 'cost' => '20']]]);

        $changed = ($this->save)(['lines' => [['name' => 'Ink', 'cost' => '15'], ['name' => 'Hat', 'cost' => '20']]]);

        expect($changed->isError)->toBeFalse($changed->text)
            ->and($this->expense->refresh()->lines)->toBe($lines = [['name' => 'Ink', 'cost' => '15'], ['name' => 'Hat', 'cost' => '20']]);

        foreach ([[[['name' => 'Ink', 'cost' => '15'], ['name' => 'Tie', 'cost' => '15']], 'lines.1.cost'], [[...$lines, ['name' => 'Tie']], 'lines']] as [$sent, $at]) {
            expect(array_keys(($this->save)(['lines' => $sent])->structured['errors'] ?? []))->toBe([$at])
                ->and($this->expense->refresh()->lines)->toBe($lines);
        }
    });

    it('has no more of a block than its picker gives', function (): void {
        ($this->serve)(fn (): array => [Builder::make('lines')->blocks([Block::make('total')->maxItems(1)->schema([TextInput::make('name')])])]);
        $total = fn (string $name): array => ['type' => 'total', 'data' => ['name' => $name]];

        expect(($this->save)(['lines' => [$total('a'), $total('b')]])->structured['errors']['lines'][0] ?? '')->toContain('[total]')
            ->and(($this->save)(['lines' => [$total('a')]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe([$total('a')]);
    });

    it('has as many of a block as its picker gives for the other answers', function (): void {
        ($this->serve)(fn (): array => [
            Builder::make('lines')->blocks([Block::make('total')->maxItems(fn (Get $get): int => $get('../title') === 'Two' ? 2 : 1)->schema([TextInput::make('name')])]),
            TextInput::make('title'),
        ]);
        $totals = array_map(fn (string $name): array => ['type' => 'total', 'data' => ['name' => $name]], ['a', 'b']);

        expect(($this->save)(['lines' => $totals])->structured['errors'] ?? [])->toHaveKey('lines')
            ->and(($this->save)(['title' => 'Two', 'lines' => $totals])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe($totals);
    });
});

/*
 * What a person does to a list in the panel is what says whether an agent may:
 * the page is filled and saved as a browser does it, and the same items are
 * sent to the tool.
 */
describe('a list a person changes in the panel', function (): void {
    beforeEach(function (): void {
        $this->lists = [
            'repeater' => [fn (array $schema): Component => Repeater::make('lines')->schema($schema), fn (array $item): array => $item, ''],
            'builder' => [fn (array $schema): Component => Builder::make('lines')->blocks([Block::make('fare')->schema($schema)]), fn (array $item): array => ['type' => 'fare', 'data' => $item], 'data.'],
        ];

        /** Fills these fields of the items by their place, saves, and answers what was saved. */
        $this->panel = function (array $changes, string $within): array {
            Filament::setCurrentPanel('desk');
            Filament::getCurrentPanel()->breadcrumbs(false);
            $this->actingAs($this->agent, 'web');
            $page = Livewire::test(EditExpense::class, ['record' => $this->expense->id])->assertOk();
            $lines = $page->instance()->form->getRawState();

            foreach ($changes as $place => $fields) {
                foreach ($fields as $name => $value) {
                    // Filament keys the items, and a test says which by its place.
                    $path = array_reduce(explode('.', "{$place}.{$within}{$name}"), fn (string $at, string $part): string => "{$at}.".(ctype_digit($part) ? array_keys(Arr::get($lines, $at))[(int) $part] : $part), 'lines');
                    $page->assertFormFieldIsEnabled($path)->fillForm([$path => $value]);
                }
            }

            $page->call('save')->assertHasNoFormErrors();

            return $this->expense->refresh()->lines;
        };
    });

    it('is changed in the same way by the tool, whatever its buttons', function (string $kind, array $schema, array $sent): void {
        [$list, $as, $within] = $this->lists[$kind];
        $lines = array_map($as, [['key' => 'K', 'name' => 'A', 'price' => '5'], ['key' => 'L', 'name' => 'B', 'price' => '5']]);
        $lines = array_map(fn (array $line): array => $as(array_intersect_key($line['data'] ?? $line, $schema)), $lines);

        foreach ([['C', 'D'], ['C', 'A'], ['B', 'A']] as $names) {
            ($this->serve)(fn (): array => [$list(array_values(array_map(fn (Closure $field): Component => $field(), $schema)))]);
            $this->expense->update(['lines' => $lines]);
            $saved = ($this->panel)([['name' => $names[0]], ['name' => $names[1]]], $within);

            foreach (range(0, 7) as $buttons) {
                ($this->serve)(fn (): array => [$list(array_values(array_map(fn (Closure $field): Component => $field(), $schema)))
                    ->addable(($buttons & 1) === 0)->deletable(($buttons & 2) === 0)->reorderable(($buttons & 4) === 0)]);
                $this->expense->update(['lines' => $lines]);
                $result = ($this->save)(['lines' => array_map(fn (array $line): array => $as(array_intersect_key($line['data'] ?? $line, array_flip(['name', ...$sent]))), $saved)]);

                expect($result->isError)->toBeFalse(implode($names)." {$buttons} {$result->text}")
                    ->and($this->expense->refresh()->lines)->toEqual($saved);
            }
        }
    })->with(['repeater', 'builder'])->with([
        'open fields alone' => [['name' => fn (): Component => TextInput::make('name')], []],
        'a hidden key' => [['key' => fn (): Component => Hidden::make('key'), 'name' => fn (): Component => TextInput::make('name')], ['key']],
        'a price that is closed' => [['name' => fn (): Component => TextInput::make('name'), 'price' => fn (): Component => TextInput::make('price')->disabled()->dehydrated()], ['price']],
        'a price that is closed and is what a new one starts with' => [['name' => fn (): Component => TextInput::make('name'), 'price' => fn (): Component => TextInput::make('price')->default('5')->disabled()->dehydrated()], ['price']],
    ]);

    it('keeps what no agent fills of an item that says more than a new one starts with', function (string $kind): void {
        [$list, $as, $within] = $this->lists[$kind];
        ($this->serve)(fn (): array => [$list([Hidden::make('key'), TextInput::make('name'), TextInput::make('price')->default('5')->disabled()->dehydrated()])]);
        $this->expense->update(['lines' => $lines = [$as(['key' => 'k1', 'name' => 'A', 'price' => '5'])]]);
        $saved = ($this->panel)([['name' => 'C']], $within);
        $this->expense->update(['lines' => $lines]);

        // A new one can have that price as well, so it says nothing.
        expect(($this->save)(['lines' => [$as(['name' => 'C', 'price' => '5'])]])->structured['errors']['lines'][0] ?? '')->toContain('[key]')
            ->and($this->expense->refresh()->lines)->toEqual($lines)
            ->and(($this->save)(['lines' => [$as(['key' => 'k1', 'name' => 'C'])]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toEqual($saved)
            // One that is new takes nothing from those that are all there.
            ->and(($this->save)(['lines' => [$as(['name' => 'D', 'price' => '5']), $as(['name' => 'C', 'price' => '5'])]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toEqual([$as(['key' => null, 'name' => 'D', 'price' => '5']), $saved[0]]);
    })->with(['repeater', 'builder']);

    it('is saved as the panel saves it', function (Closure $list, array $lines, array $changes, array $sent = []): void {
        ($this->serve)(fn (): array => [$list(Repeater::make('lines'))]);
        $this->expense->update(['lines' => $lines]);
        $saved = ($this->panel)($changes, '');
        $this->expense->update(['lines' => $lines]);

        // Sent as it is saved, but for what is left out.
        $result = ($this->save)(['lines' => $sent === [] ? $saved : $sent]);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->lines)->toEqual($saved);
    })->with([
        'two changed into the same where nobody moves one' => [
            fn (Repeater $list): Component => $list->addable(false)->reorderable(false)->schema([TextInput::make('name'), Toggle::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()]),
            [['name' => 'Book', 'locked' => true, 'rate' => '100'], ['name' => 'Pen', 'locked' => true, 'rate' => '50']],
            [['name' => 'Pen', 'locked' => false, 'rate' => '200'], ['locked' => false, 'rate' => '200']],
        ],
        'one unlocked and given what the next is locked at' => [
            fn (Repeater $list): Component => $list->reorderable(false)->schema([TextInput::make('name'), Toggle::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated(), TextInput::make('price')->default('5')->disabled()->dehydrated()]),
            [['name' => 'A', 'locked' => true, 'rate' => '2', 'price' => null], ['name' => 'B', 'locked' => true, 'rate' => '1', 'price' => null]],
            [['locked' => false, 'rate' => '1'], ['name' => 'C']],
        ],
        'two that could be each other and leave nothing out' => [
            fn (Repeater $list): Component => $list->schema([TextInput::make('name'), Toggle::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated(), TextInput::make('price')->default('5')->disabled()->dehydrated()]),
            [['name' => 'A', 'locked' => true, 'rate' => '1', 'price' => null], ['name' => 'B', 'locked' => false, 'rate' => '1', 'price' => null]],
            [['name' => 'C'], ['name' => 'D']],
        ],
        'two with the same name and rate where nobody moves one, each locked as the other was' => [
            fn (Repeater $list): Component => $list->addable(false)->deletable(false)->reorderable(false)->schema([TextInput::make('name'), Toggle::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()]),
            [['name' => 'A', 'locked' => true, 'rate' => '1'], ['name' => 'A', 'locked' => false, 'rate' => '1']],
            [['locked' => false], ['locked' => true]],
        ],
        'all of a list of its own unlocked, and sent whole' => [
            fn (Repeater $list): Component => $list->schema([TextInput::make('name'), Repeater::make('of')->schema([TextInput::make('part'), Toggle::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()])]),
            [['name' => 'A', 'of' => [['part' => 'x', 'locked' => true, 'rate' => '1'], ['part' => 'y', 'locked' => true, 'rate' => '2']]]],
            [['of.0.locked' => false, 'of.1.locked' => false]],
        ],
        'two unlocked, each given another value' => [
            fn (Repeater $list): Component => $list->reorderable(false)->schema([TextInput::make('name'), Toggle::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated(), TextInput::make('price')->default('5')->disabled()->dehydrated()]),
            [['name' => 'A', 'locked' => true, 'rate' => '1', 'price' => null], ['name' => 'B', 'locked' => true, 'rate' => '2', 'price' => null]],
            [['locked' => false, 'rate' => '3'], ['locked' => false, 'rate' => '4']],
        ],
        'a field with a default in a section that is hidden' => [
            fn (Repeater $list): Component => $list->addable(false)->deletable(false)->schema([TextInput::make('name'), Toggle::make('show'), Section::make()->visible(fn (Get $get): bool => (bool) $get('show'))->schema([TextInput::make('extra')->default('D')])]),
            [['name' => 'A', 'show' => false]],
            [['name' => 'B']],
        ],
        'a hidden field that is saved even so' => [
            fn (Repeater $list): Component => $list->addable(false)->deletable(false)->schema([TextInput::make('name'), TextInput::make('code')->hidden()->dehydratedWhenHidden()]),
            [['name' => 'A', 'code' => 'C1']],
            [['name' => 'B']],
        ],
        'one of a hidden section that is saved even so' => [
            fn (Repeater $list): Component => $list->schema([TextInput::make('name'), Section::make()->hidden()->dehydratedWhenHidden()->schema([TextInput::make('code')])]),
            [['name' => 'A', 'code' => 'C1']],
            [['name' => 'B']],
        ],
        'lists that are closed and hold the same' => [
            fn (Repeater $list): Component => $list->reorderable(false)->schema([TextInput::make('name'), Repeater::make('tags')->disabled()->dehydrated()->schema([TextInput::make('label')])]),
            [['name' => 'A', 'tags' => [['label' => 'x']]], ['name' => 'B', 'tags' => [['label' => 'x']]]],
            [['name' => 'B'], ['name' => 'A']],
        ],
        'one whose hook closes a field that is left out' => [
            fn (Repeater $list): Component => $list->schema([Hidden::make('key'), TextInput::make('name')->afterStateUpdated(fn (Set $set) => $set('locked', true)), Hidden::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()]),
            [['key' => 'k1', 'name' => 'Pen', 'locked' => false, 'rate' => '100']],
            [['name' => 'Ink']],
            [['key' => 'k1', 'name' => 'Ink']],
        ],
        'one whose hook clears a field and closes it' => [
            fn (Repeater $list): Component => $list->schema([Hidden::make('key'), TextInput::make('name')->afterStateUpdated(function (Set $set): void {
                $set('rate', '0');
                $set('locked', true);
            }), Hidden::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()]),
            [['key' => 'k1', 'name' => 'Pen', 'locked' => false, 'rate' => '100']],
            [['name' => 'Ink']],
            [['key' => 'k1', 'name' => 'Ink']],
        ],
    ]);

    it('holds what was sent for an item, though the hook of a later field of it writes there', function (array $sent, array $saved): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('address'),
            TextInput::make('customer')->afterStateUpdated(fn (Set $set) => $set('address', null)),
            TextInput::make('percent')->afterStateUpdated(fn (Set $set, ?string $state) => filled($state) ? $set('amount', null) : null),
            TextInput::make('amount')->afterStateUpdated(fn (Set $set, ?string $state) => filled($state) ? $set('percent', null) : null),
        ])]);
        $line = ['address' => 'Hill', 'customer' => 'Bob', 'percent' => null, 'amount' => null];
        $this->expense->update(['lines' => [$line]]);

        expect(($this->save)(['lines' => array_map(fn (array $one): array => [...$line, ...$one], $sent)])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe(array_map(fn (array $one): array => [...$line, ...$one], $saved));
    })->with([
        'one that was there and one that was not' => [[['amount' => '1'], ['address' => 'Quay', 'customer' => 'Ann']], [['amount' => '1'], ['address' => 'Quay', 'customer' => 'Ann']]],
        'one with another customer at the same address' => [[['customer' => 'Ann']], [['customer' => 'Ann']]],
        // A person who fills in both has the last of them.
        'two that empty each other' => [[['percent' => '5', 'amount' => '1']], [['amount' => '1']]],
    ]);

    it('keeps what an item had though the hook of another item closes it', function (): void {
        ($this->serve)(fn (): array => [
            Hidden::make('answer'),
            Repeater::make('lines')->schema([
                Hidden::make('key'),
                TextInput::make('kind')->afterStateUpdated(fn (Set $set, ?string $state) => $state === 'contract' ? $set('../../answer', 'locked') : null),
                TextInput::make('rate')->disabled(fn (Get $get): bool => $get('../../answer') === 'locked')->dehydrated(),
            ]),
        ]);
        $this->expense->update(['answer' => 'open', 'lines' => [['key' => 'k1', 'kind' => 'fare', 'rate' => '20'], ['key' => 'k2', 'kind' => 'fare', 'rate' => '50']]]);

        expect(($this->save)(['lines' => [['key' => 'k1', 'kind' => 'fare'], ['key' => 'k2', 'kind' => 'contract']]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe([['key' => 'k1', 'kind' => 'fare', 'rate' => '20'], ['key' => 'k2', 'kind' => 'contract', 'rate' => '50']]);
    });

    it('is told by keys and values in whatever order they are sent', function (bool $closed): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'), TextInput::make('name'), TextInput::make('price')->disabled()->dehydrated(), KeyValue::make('tags')->disabled($closed)->dehydrated(),
        ])]);
        $line = fn (string $key, string $name, string $size): array => ['key' => $key, 'name' => $name, 'price' => '5', 'tags' => ['size' => $size, 'colour' => 'blue']];
        $this->expense->update(['lines' => [$line('k1', 'Top', 'S'), $line('k2', 'Top', 'M')]]);
        $sent = fn (string $name, string $size): array => ['name' => $name, 'price' => '5', 'tags' => ['colour' => 'blue', 'size' => $size]];
        // Closed, they say which it is though its name is changed.
        [$shirt, $blouse] = $closed ? ['Shirt', 'Blouse'] : ['Top', 'Top'];

        expect(($this->save)(['lines' => [$sent($shirt, 'M'), $sent($blouse, 'S')]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual([$line('k2', $shirt, 'M'), $line('k1', $blouse, 'S')]);
    })->with(['that are open' => false, 'that are closed' => true]);

    it('is asked again once the hook of a field after the list has run', function (string $answer, array $sent, string $rate): void {
        ($this->serve)(fn (): array => [
            Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name'), TextInput::make('rate')->disabled(fn (Get $get): bool => $get('../../answer') === 'locked')->dehydrated()]),
            TextInput::make('title')->afterStateUpdated(fn (Set $set, ?string $state) => $set('answer', $state)),
            Hidden::make('answer'),
        ]);
        $this->expense->update(['answer' => $answer, 'lines' => [['key' => 'k1', 'name' => 'Pen', 'rate' => '100']]]);

        expect(($this->save)($sent)->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe([['key' => 'k1', 'name' => 'Ink', 'rate' => $rate]]);
    })->with([
        'which closes one that is left out' => ['open', ['title' => 'locked', 'lines' => [['key' => 'k1', 'name' => 'Ink']]], '100'],
        'which opens one that was sent' => ['locked', ['title' => 'open', 'lines' => [['key' => 'k1', 'name' => 'Ink', 'rate' => '7']]], '7'],
        'which opens one that is left out' => ['locked', ['title' => 'open', 'lines' => [['key' => 'k1', 'name' => 'Ink']]], '100'],
    ]);

    it('has a field changed that was closed until another answer opened it', function (string $kind): void {
        [$list, $as, $within] = $this->lists[$kind];
        ($this->serve)(fn (): array => [$list([
            Hidden::make('kind'),
            TextInput::make('stop')->disabled(fn (Get $get): bool => $get('kind') !== 'trip' || $get('name') !== 'Express')->dehydrated(),
            TextInput::make('name')->live(),
        ])]);
        $this->expense->update(['lines' => $lines = [$as(['kind' => 'trip', 'stop' => 'Giza', 'name' => 'Bus'])]]);
        $saved = ($this->panel)([['name' => 'Express', 'stop' => 'Cairo']], $within);
        $this->expense->update(['lines' => $lines]);

        expect(($this->save)(['lines' => $saved])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual($saved)
            ->and(($this->save)(['lines' => [$as(['kind' => 'trip', 'stop' => 'Luxor', 'name' => 'Tram'])]])->isError)->toBeTrue()
            ->and($this->expense->refresh()->lines)->toEqual($saved);
    })->with(['repeater', 'builder']);

    it('is told apart in the same way whatever order its items are sent in', function (array $sent, array $keys): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name'), TextInput::make('note'), TextInput::make('price')->disabled()->dehydrated()])]);
        $lines = [
            ['key' => 'k1', 'name' => 'Pen', 'note' => 'red', 'price' => '5'],
            ['key' => 'k2', 'name' => 'Book', 'note' => 'blue', 'price' => '5'],
            ['key' => 'k3', 'name' => 'Cap', 'note' => 'red', 'price' => '7'],
        ];

        foreach ([[0, 1, 2], [0, 2, 1], [1, 0, 2], [1, 2, 0], [2, 0, 1], [2, 1, 0]] as $order) {
            $this->expense->update(['lines' => $lines]);
            $result = ($this->save)(['lines' => array_values(array_filter(array_map(fn (int $at): ?array => $sent[$at] ?? null, $order)))]);
            $saved = array_column($this->expense->refresh()->lines, 'key', 'name');

            expect($result->isError)->toBeFalse(implode($order)." {$result->text}")
                ->and(array_replace($keys, $saved))->toBe($keys);
        }
    })->with([
        'one named by its key and one as near to it' => [[['name' => 'Pen', 'note' => 'green', 'price' => '5'], ['key' => 'k1', 'name' => 'Ink', 'note' => 'red', 'price' => '5']], ['Pen' => 'k2', 'Ink' => 'k1']],
        'one that is as it was and one like it' => [[['name' => 'Pen', 'note' => 'red', 'price' => '5'], ['name' => 'Ink', 'note' => 'red', 'price' => '5']], ['Pen' => 'k1', 'Ink' => 'k2']],
    ]);

    it('is refused where nothing says which one an item is, and what would be lost is named', function (array $sent, string $names): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name'), TextInput::make('note'), TextInput::make('price')->disabled()->dehydrated()])]);
        $lines = [
            ['key' => 'k1', 'name' => 'Pen', 'note' => 'red', 'price' => '5'],
            ['key' => 'k2', 'name' => 'Book', 'note' => 'blue', 'price' => '5'],
            ['key' => 'k3', 'name' => 'Cap', 'note' => 'red', 'price' => '7'],
        ];
        $this->expense->update(['lines' => $lines]);

        foreach ([$sent, array_reverse($sent)] as $items) {
            expect(($this->save)(['lines' => $items])->structured['errors'] ?? [])->toHaveKeys(['lines'])
                ->and($this->expense->refresh()->lines)->toBe($lines);
        }

        expect(($this->save)(['lines' => $sent])->structured['errors']['lines'][0])->toContain("[{$names}]");
    })->with([
        'two with the price of two' => [[['name' => 'Ink', 'price' => '5'], ['name' => 'Nib', 'price' => '5'], ['name' => 'Hat', 'price' => '7']], 'key'],
        'two with the price of one' => [[['name' => 'Ink', 'price' => '7'], ['name' => 'Nib', 'price' => '7']], 'key'],
        'two that are as they were but for a note left out' => [[['name' => 'Pen', 'price' => '5'], ['name' => 'Book', 'price' => '5']], 'key'],
        'one that is changed' => [[['name' => 'Pen', 'note' => 'red'], ['name' => 'Book', 'note' => 'green'], ['name' => 'Cap', 'note' => 'red']], 'key, price'],
        'one in the place of another' => [[['key' => 'k1', 'name' => 'Pen'], ['key' => 'k2', 'name' => 'Book'], ['name' => 'New']], 'key, price'],
        'none of them' => [[['name' => 'New']], 'key, price'],
        'one as it was and one with its price' => [[['name' => 'Cap', 'note' => 'red'], ['name' => 'Hat', 'price' => '7']], 'key, price'],
        'one with nothing for what no agent fills' => [[['key' => null, 'name' => 'Ink', 'note' => null, 'price' => null]], 'key, price'],
    ]);

    it('is not taken for a new one with a value no answer opens', function (Closure $list, array $line, array $sent, string $names): void {
        ($this->serve)(fn (): array => [$list()]);
        $this->expense->update(['lines' => [$line]]);
        $result = ($this->save)(['lines' => [$sent]]);

        expect($result->structured['errors']['lines'][0] ?? '')->toContain("[{$names}]")
            ->and($this->expense->refresh()->lines)->toBe([$line]);
    })->with([
        'its default' => [
            fn (): Component => Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('status')->default('draft')->disabled()->dehydrated(), TextInput::make('amount')->disabled(fn (Get $get): bool => $get('status') === 'paid')->dehydrated()]),
            ['name' => 'Bus', 'status' => 'paid', 'amount' => '5'], ['name' => 'Bus', 'status' => 'draft', 'amount' => '9'], 'status, amount',
        ],
        'one its own value closes' => [
            fn (): Component => Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('rate')->disabled(fn (?string $state): bool => $state === 'fixed')->dehydrated()]),
            ['name' => 'Bus', 'rate' => 'fixed'], ['name' => 'Cab', 'rate' => '9'], 'rate',
        ],
        'nothing for the key of a block' => [
            fn (): Component => Builder::make('lines')->blocks([Block::make('fare')->schema([Hidden::make('key'), TextInput::make('name')])]),
            ['type' => 'fare', 'data' => ['key' => 'k1', 'name' => 'Bus']], ['type' => 'fare', 'data' => ['key' => null, 'name' => 'Cab']], 'key',
        ],
        'nothing for the key of an item of its own' => [
            fn (): Component => Repeater::make('lines')->schema([TextInput::make('name'), Repeater::make('of')->schema([Hidden::make('key'), TextInput::make('part')])]),
            ['name' => 'Bus', 'of' => [['key' => 'k1', 'part' => 'A']]], ['name' => 'Cab', 'of' => [['key' => null, 'part' => 'B']]], 'of.key',
        ],
    ]);

    it('is known by no value that a person could have typed for it', function (Closure $list, array $sent, bool $isTaken): void {
        $rate = fn (): array => [Hidden::make('key'), TextInput::make('name'), TextInput::make('unit')->disabled()->dehydrated(), Toggle::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()];
        ($this->serve)(fn (): array => [$list(Repeater::make('lines'))->schema($rate())]);
        $isKeyed = ! $isTaken;
        $lines = [['key' => $isKeyed ? 'k1' : null, 'name' => 'Book', 'unit' => 'USD', 'locked' => true, 'rate' => '100'], ['key' => $isKeyed ? 'k2' : null, 'name' => 'Pen', 'unit' => 'USD', 'locked' => true, 'rate' => '50']];
        $this->expense->update(['lines' => $lines]);
        $result = ($this->save)(['lines' => $sent]);

        expect($result->isError)->toBe(! $isTaken, $result->text)
            ->and($this->expense->refresh()->lines)->toEqual($isTaken ? array_map(fn (array $line): array => ['key' => null, 'unit' => 'USD', ...$line], $sent) : $lines);
    })->with([
        'two unlocked, each given what the other had' => [fn (Repeater $list): Repeater => $list, [['name' => 'Book', 'unit' => 'USD', 'locked' => false, 'rate' => '50'], ['name' => 'Pen', 'unit' => 'USD', 'locked' => false, 'rate' => '100']], false],
        'one unlocked and given what one that is gone had' => [fn (Repeater $list): Repeater => $list->addable(false), [['name' => 'Pen', 'locked' => false, 'rate' => '100']], false],
        'one unlocked and given what another still has' => [fn (Repeater $list): Repeater => $list->addable(false), [['name' => 'Ink', 'locked' => true, 'rate' => '50'], ['name' => 'Book', 'locked' => false, 'rate' => '50']], true],
    ]);

    it('is nobody\'s to lose where the form made it up to start with', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title')]);
        ExpenseResource::$actions = fn (): array => [
            Action::make('adjust')
                ->schema([Repeater::make('lines')->schema([Hidden::make('key')->default(fn (): string => (string) Str::uuid()), TextInput::make('name')])])
                ->action(fn (array $data, Expense $record) => $record->update($data)),
        ];
        $this->refreshMcpTools();
        $result = $this->callMcpTool('filament_adjust_expense', ['id' => $this->expense->id, 'lines' => [['name' => 'Pen'], ['name' => 'Ink']]], $this->agent);

        expect($result->isError)->toBeFalse($result->text)
            ->and(array_column($this->expense->refresh()->lines, 'name'))->toBe(['Pen', 'Ink'])
            ->and(array_filter(array_column($this->expense->lines, 'key')))->toHaveCount(2);
    });

    it('is a group\'s own where a person filled only the list in it', function (string $change): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key')->default(fn (): string => (string) Str::uuid()),
            Repeater::make('stops')->schema([Hidden::make('uid')->default(fn (): string => (string) Str::uuid()), TextInput::make('city')]),
        ])]);
        $line = fn (string $key, string $city): array => ['key' => $key, 'stops' => [['uid' => "{$key}-1", 'city' => $city]]];
        $this->expense->update(['lines' => $lines = [$line('k1', 'Cairo'), $line('k2', 'Luxor')]]);
        $changed = $change === 'deleted' ? [$line('k2', 'Giza')] : [$line('k2', 'Giza'), $line('k1', 'Cairo')];
        $bare = array_map(fn (array $one): array => ['stops' => [['city' => $one['stops'][0]['city']]]], $changed);

        // Whose key a changed group had is nobody's to say, so none goes to another.
        expect(($this->save)(['lines' => $bare])->structured['errors']['lines'][0] ?? '')->toContain('[key, stops.uid]')
            ->and($this->expense->refresh()->lines)->toBe($lines)
            ->and(($this->save)(['lines' => $changed])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe($changed);
    })->with(['deleted', 'moved']);

    it('is a saved item\'s own though all a person fills is as a new one starts', function (array $saved, array $sent): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key')->default(fn (): string => (string) Str::uuid()), TextInput::make('qty')->default('1'), Toggle::make('active')->default(true),
        ])]);
        $this->expense->update(['lines' => $saved]);

        foreach ([$this->save, $this->adjust] as $call) {
            expect(last($call(['lines' => $sent])->structured['errors'] ?? [['']])[0])->toContain('[key]')
                ->and($this->expense->refresh()->lines)->toBe($saved);
        }
    })->with([
        'one of two' => [[['key' => 'k1', 'qty' => '1', 'active' => true], ['key' => 'k2', 'qty' => '5', 'active' => true]], [['key' => 'k2', 'qty' => '5', 'active' => true], ['qty' => '2', 'active' => true]]],
        'the only one' => [[['key' => 'k1', 'qty' => '1', 'active' => true]], [['qty' => '99', 'active' => false], ['qty' => '2', 'active' => true]]],
    ]);

    it('is a saved item\'s own under a name the form has no field for, as the panel keeps it', function (bool $isBlocks): void {
        [$list, $as] = [
            fn (array $schema): Component => $isBlocks ? Builder::make('lines')->blocks([Block::make('fare')->schema($schema)]) : Repeater::make('lines')->schema($schema),
            fn (array $line): array => $isBlocks ? ['type' => 'fare', 'data' => $line] : $line,
        ];
        ($this->serve)(fn (): array => [$list([TextInput::make('name'), Group::make([TextInput::make('note')])->statePath('more')])]);
        $line = fn (string $name, string $ref): array => $as(['name' => $name, 'more' => ['note' => 'x', 'ref' => $ref], 'left' => null]);
        $read = fn (string $name): array => $as(['name' => $name, 'more' => ['note' => 'x']]);

        foreach ([$this->save, $this->adjust] as $call) {
            $this->expense->refresh()->update(['lines' => $lines = [$line('Pen', 'r1'), $line('Ink', 'r2')]]);

            foreach ([[$read('Pen'), $read('Ink')], [$read('Ink'), $read('Pen')], [$line('Cap', 'r1'), $read('Ink')]] as $at => $sent) {
                expect($call(['lines' => $sent])->structured['errors'] ?? [])->toBe([])
                    ->and($this->expense->refresh()->lines)->toEqual([$lines, array_reverse($lines), [$line('Cap', 'r1'), $line('Ink', 'r2')]][$at]);
                $this->expense->update(['lines' => $lines]);
            }

            // Nothing says whose it was, nor does a name of nobody's.
            expect(last($call(['lines' => [$read('Cap'), $read('Ink')]])->structured['errors'] ?? [['']])[0])->toContain('[more.ref]')
                ->and(array_key_first($call(['lines' => [$line('Pen', 'r3'), $read('Ink')]])->structured['errors'] ?? []))->toEndWith('more.ref')
                ->and($this->expense->refresh()->lines)->toEqual($lines);
        }
    })->with(['of a Repeater' => false, 'of a Builder' => true]);

    it('is a saved item\'s own whatever it is: of a block with no field, empty, or under a name with a dot', function (): void {
        ($this->serve)(fn (): array => [Builder::make('lines')->blocks([
            Block::make('import')->schema([TextEntry::make('label')->state('Imported')]),
            Block::make('fare')->schema([TextInput::make('name')]),
        ])]);
        $import = fn (array $data): array => ['type' => 'import', 'data' => $data];
        $fare = fn (string $name, array $more = []): array => ['type' => 'fare', 'data' => ['name' => $name, ...$more]];
        $more = ['ref' => 'r1', 'tags' => [], 'v1.2' => 'x', 'meta' => ['v1.2' => 'y', 'empty' => []]];

        foreach ([$this->save, $this->adjust] as $call) {
            foreach ([
                [[$import(['ref' => 'r1']), $fare('Pen')], [$import([]), $fare('Cap')], [$import(['ref' => 'r1']), $fare('Cap')]],
                [[$fare('Pen', $more)], [$fare('Cap', $more)], [$fare('Cap', $more)]],
                [[$fare('Pen', $more), $fare('Ink')], [$fare('Ink'), $fare('Pen')], [$fare('Ink'), $fare('Pen', $more)]],
            ] as [$lines, $sent, $kept]) {
                $this->expense->refresh()->update(['lines' => $lines]);

                expect($call(['lines' => $sent])->structured['errors'] ?? [])->toBe([])
                    ->and($this->expense->refresh()->lines)->toEqual($kept);
            }
        }
    });

    it('keeps what no field holds beside a Hidden one of the same spelling, and under any name', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), Hidden::make('meta.code')])]);
        $line = ['name' => 'Pen', 'ref' => 'p1', 'meta.code' => 'imported', 'meta' => ['code' => 'saved'], 'a\\' => ['b' => 'c'], 'd\\.e' => 'f'];

        foreach ([$this->save, $this->adjust] as $call) {
            $this->expense->refresh()->update(['lines' => [$line]]);

            expect($call(['lines' => [['name' => 'Cap', 'ref' => 'p1']]])->structured['errors'] ?? [])->toBe([])
                ->and($this->expense->refresh()->lines)->toEqual([['name' => 'Cap'] + $line]);
        }
    });

    it('keeps what is empty and no field holds as it is sent, and is told by none of it', function (array $ink): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name')])]);
        $empty = ['tags' => [], 'archived' => false, 'by' => null];
        $this->expense->update(['lines' => [['name' => 'Pen', ...$empty], $ink]]);

        expect(($this->save)(['lines' => $sent = [$ink, ['name' => 'Cap', ...$empty]]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual($sent);

        // Any item can hold the same, so it says nothing of which one it is.
        $this->expense->update(['lines' => $lines = [['name' => 'Pen', 'ref' => 'p1', ...$empty]]]);
        expect(($this->save)(['lines' => [['name' => 'Cap', ...$empty]]])->structured['errors']['lines'][0] ?? '')->toContain('[ref]')
            // Nor does nothing sent for what is there take it away.
            ->and(($this->save)(['lines' => [['name' => 'Cap', 'ref' => []]]])->structured['errors']['lines'][0] ?? '')->toContain('[ref]')
            ->and(($this->save)(['lines' => [['name' => 'Cap', 'ref' => ['x' => []]]]])->structured['errors']['lines'][0] ?? '')->toContain('[ref]')
            ->and($this->expense->refresh()->lines)->toBe($lines);
    })->with(['beside one with a key' => [['name' => 'Ink', 'ref' => 'i1']], 'beside one with nothing' => [['name' => 'Ink']]]);

    it('can go from a list in an item where the rest of that one is as it was read', function (array $stops, array $sent, bool $isTaken): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), Repeater::make('stops')->schema([TextInput::make('city')])])]);
        $this->expense->update(['lines' => $lines = [['name' => 'Taxi', 'stops' => $stops], ['name' => 'Food']]]);
        $result = ($this->save)(['lines' => $now = [['name' => 'Taxi', 'stops' => $sent], ['name' => 'Food']]]);

        expect($result->isError)->toBe(! $isTaken, $result->text)
            ->and($this->expense->refresh()->lines)->toEqual($isTaken ? [$now[0], [...$now[1], 'stops' => []]] : $lines);
    })->with([
        'the only one with a value of its own' => [[['city' => 'Giza'], ['city' => 'Cairo', 'ref' => 'c1'], ['city' => 'Luxor']], [['city' => 'Giza'], ['city' => 'Luxor']], true],
        'though the rest is in another order' => [[['city' => 'Giza'], ['city' => 'Cairo', 'ref' => 'c1'], ['city' => 'Luxor']], [['city' => 'Luxor'], ['city' => 'Giza']], true],
        'not where one of the rest is changed' => [[['city' => 'Giza'], ['city' => 'Cairo', 'ref' => 'c1'], ['city' => 'Luxor']], [['city' => 'Giza'], ['city' => 'Aswan']], false],
        'nor where one reads as the one that is gone' => [[['city' => 'Cairo'], ['city' => 'Cairo', 'ref' => 'c1']], [['city' => 'Cairo']], false],
    ]);

    it('can go from one list in an item with the last one of another', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), Repeater::make('stops')->schema([TextInput::make('city')]), Repeater::make('fees')->schema([TextInput::make('fee')])])]);
        $this->expense->update(['lines' => $lines = [['name' => 'Trip', 'stops' => [['city' => 'Giza'], ['city' => 'Cairo', 'ref' => 'c1']], 'fees' => [['fee' => '1']]]]]);

        // One that is left out is not one with nothing in it.
        expect(($this->save)(['lines' => [['name' => 'Trip', 'stops' => [['city' => 'Giza']]]]])->isError)->toBeTrue()
            ->and($this->expense->refresh()->lines)->toBe($lines);

        expect(($this->save)(['lines' => $sent = [['name' => 'Trip', 'stops' => [['city' => 'Giza']], 'fees' => []]]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual($sent);

        // A new one that reads as what is left of it is not it, whether that one is there as it was or changed.
        foreach ([['name' => 'Trip'], ['name' => 'Bus']] as $as) {
            $this->expense->update(['lines' => $one = [['name' => 'Trip', 'stops' => [['city' => 'Cairo', 'ref' => 'c1']], 'fees' => [['fee' => '1']]]]]);
            $result = ($this->save)(['lines' => [['name' => 'Trip', 'stops' => [], 'fees' => [['fee' => '1']]], [...$as, 'stops' => [['city' => 'Cairo']], 'fees' => [['fee' => '1']]]]]);
            expect($this->expense->refresh()->lines)->toEqual($result->isError ? $one : [['name' => 'Trip', 'stops' => [], 'fees' => [['fee' => '1']]], ...$one])
                ->and($result->isError)->toBe($as['name'] === 'Bus');
        }

        // With nothing left in any it says nothing of which one it is: that can be the new one.
        $this->expense->update(['lines' => $lines]);
        expect(($this->save)(['lines' => [['name' => 'Trip', 'stops' => [], 'fees' => []], ['name' => 'New', 'stops' => [['city' => 'Luxor']], 'fees' => []]]])->isError)->toBeTrue()
            ->and($this->expense->refresh()->lines)->toBe($lines);
    });

    it('keeps what is empty in its own list wherever it goes, but for a name no agent answers', function (): void {
        config()->set('mcp-bridge.security.withhold', ['permissions']);
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), Repeater::make('stops')->schema([TextInput::make('city')])])]);
        $this->expense->update(['lines' => [$trip = ['name' => 'Trip', 'stops' => [['city' => 'Giza', 'tags' => []]]], $other = ['name' => 'Other', 'stops' => [['city' => 'Rome']], 'permissions' => []]]]);

        expect(($this->save)(['lines' => $sent = [['name' => 'Other', 'stops' => [['city' => 'Rome']]], [...$trip, 'name' => 'Bus']]])->structured['errors'] ?? [])->toBe([])
            ->and(array_map(fn (array $line): array => Arr::except($line, 'permissions'), $this->expense->refresh()->lines))->toEqual($sent);

        $this->expense->update(['lines' => [[...$other, 'rights' => []]]]);
        ($this->save)(['lines' => [Arr::except($other, 'permissions'), ['name' => 'New', 'stops' => [], 'permissions' => [], 'rights' => ['permissions' => []]]]]);
        expect(json_encode($this->expense->refresh()->lines[1] ?? []))->not->toContain('permissions');
    });

    it('takes a group of fields or a list back as the nothing it was', function (array $item): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('about.ar'), TextInput::make('about.en'), Repeater::make('stops')->simple(TextInput::make('city'))])]);

        foreach ([[$item, ['name' => 'Food']], [$item, ['name' => 'Meal']], [['name' => 'Food'], $item], [[...$item, 'name' => 'Bus'], ['name' => 'Food']]] as $sent) {
            $this->expense->update(['lines' => [$item, ['name' => 'Food']]]);

            expect(($this->save)(['lines' => $sent])->structured['errors'] ?? [])->toBe([])
                ->and(array_column($this->expense->refresh()->lines, 'name'))->toBe(array_column($sent, 'name'))
                // A list there was nothing in is not given a blank one.
                ->and(array_filter(array_map(fn (array $one, array $now): bool => array_key_exists('stops', $one) && $now['stops'] !== [], $sent, $this->expense->lines)))->toBe([]);
        }
    })->with([[['name' => 'Taxi', 'about' => null]], [['name' => 'Taxi', 'stops' => null]], [['name' => 'Taxi', 'about' => null, 'stops' => null, 'ref' => 't1']]]);

    it('is refused where it would lose what the page added as it filled the form, wherever that is from', function (string $refs): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name')])]);
        ExpenseResource::$fill = function (array $data): array {
            $refs = array_column(array_map(fn (string $one): array => explode(':', $one), array_filter(explode(',', (string) $data['answer']))), 1, 0);

            return [...$data, 'lines' => array_map(fn (array $line): array => [...$line, 'ref' => $refs[$line['name']] ?? "{$line['name']} made up"], $data['lines'])];
        };
        $this->expense->update(['answer' => $refs, 'lines' => $lines = [['name' => 'Pen'], ['name' => 'Ink']]]);

        // Nobody can tell from here whether the page can read it again.
        expect(($this->save)(['lines' => [['name' => 'Blue ink']]])->structured['errors']['lines'][0] ?? '')->toContain('[ref]')
            ->and($this->expense->refresh()->lines)->toBe($lines);
    })->with(['another column' => ['Pen:p1,Ink:i2'], 'nowhere' => ['']]);

    it('takes nothing for a group or a list of no item it cannot tell from one that has it', function (Closure $field, string $path, mixed $had): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), ...$field()])]);
        $this->expense->update(['lines' => $lines = [['name' => 'Taxi', $path => $had], ['name' => 'Food', $path => $had]]]);

        foreach ([[['name' => 'Taxi', $path => null], $lines[1]], [$lines[1], ['name' => 'Taxi', $path => null]], [['name' => 'New', $path => null]]] as $sent) {
            expect(implode(' ', Arr::flatten(($this->save)(['lines' => $sent])->structured['errors'] ?? [])))->toContain("[{$path}]")->toContain('leave it out')
                ->and($this->expense->refresh()->lines)->toBe($lines);
        }

        // One beside all that are there is a new one.
        expect(($this->save)(['lines' => [...$lines, ['name' => 'New', $path => null]]])->structured['errors'] ?? [])->toBe([])
            ->and(array_slice($this->expense->refresh()->lines, 0, 2))->toEqual($lines);
    })->with([
        'a group' => [fn (): array => [TextInput::make('text.ar'), TextInput::make('text.en')], 'text', ['ar' => 'a', 'en' => 'b']],
        'a group with a list in it' => [fn (): array => [Repeater::make('text.stops')->schema([TextInput::make('city')])], 'text', ['stops' => [['city' => 'Giza']]]],
        'a list' => [fn (): array => [Repeater::make('stops')->schema([TextInput::make('city')])], 'stops', [['city' => 'Giza']]],
    ]);

    it('says what to leave out where no tool shows all of it', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name')])]);
        $this->expense->update(['lines' => $lines = [['name' => 'Pen', 'log' => [['by' => 'Ann', 'api_token' => 't1']]], ['name' => 'Ink', 'ref' => 'i2']]]);
        // As an agent reads them, with one more.
        $read = [['name' => 'Pen', 'log' => [['by' => 'Ann']]], $lines[1], ['name' => 'New']];

        expect(($this->save)(['lines' => $read])->structured['errors']['lines'][0] ?? '')->toContain('leave [log] out')
            ->and(($this->save)(['lines' => array_map(fn (array $line): array => Arr::except($line, 'log'), $read)])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual([...$lines, ['name' => 'New']]);
    });

    it('is not sent back where it holds a name no agent answers, whether it was guessed or not', function (array $security, string $name): void {
        config()->set('mcp-bridge.security', [...config('mcp-bridge.security'), ...$security]);
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name')])]);
        $line = fn (string $secret): array => ['name' => 'Pen', 'history' => [['at' => 'x'], [$name => $secret]]];
        $this->expense->update(['lines' => [$line('hunter2')]]);
        $errors = array_map(fn (string $secret): array => array_values(($this->save)(['lines' => [$line($secret)]])->structured['errors'] ?? []), ['hunter2', 'hunter3']);

        expect($errors[0])->toBe([['This form has no [history] field an agent can fill.']])
            ->and($errors[1])->toBe($errors[0])
            ->and(json_encode(($this->trail)()))->not->toContain('hunter');
        // Left out, it stays where it was.
        expect(($this->save)(['lines' => [['name' => 'Pen']]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toEqual([$line('hunter2')]);

        // Nor does it tell an item that is sent without its key, changed or not.
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), Hidden::make('key')])]);
        $this->expense->update(['lines' => [['key' => 'k1'] + $line('hunter2')]]);
        foreach (['Pen', 'Cap'] as $as) {
            [$right, $wrong] = array_map(fn (string $secret): array => ($this->save)(['lines' => [['name' => $as] + $line($secret)]])->structured['errors'] ?? [], ['hunter2', 'hunter3']);
            expect($right)->toBe($wrong)->not->toBe([]);
        }
    })->with(['withheld' => [['withhold' => ['pin']], 'pin'], 'a secret' => [['redact' => ['api_token']], 'api_token']]);

    it('takes nothing for a group whatever it holds under a name no agent answers', function (string $how, string $name, Closure $form, Closure $meta): void {
        $settings = in_array($how, ['withhold_input', 'accept_secrets'], true) ? [$how => [$name]] : [];
        config()->set('mcp-bridge.security', [...config('mcp-bridge.security'), ...($settings === [] ? [$how => [$name]] : [])]);
        ($this->serve)(fn (): array => [Section::make()->statePath('meta')->schema([TextInput::make('note'), ...$form()])], $settings);
        $answers = array_map(function (?string $pin) use ($meta): array {
            $this->expense->update(['meta' => $kept = ['note' => null, ...$meta($pin)]]);

            return [($this->save)(['meta' => null])->isError, $this->expense->refresh()->meta == $kept];
        }, [null, 'hunter2']);

        expect($answers)->toBe([[false, true], [false, true]]);
    })->with([
        'kept from the tool' => ['withhold_input', 'meta.pin_code', fn (): array => [TextInput::make('pin_code')], fn (?string $pin): array => ['pin_code' => $pin]],
        'withheld' => ['withhold', 'pin_code', fn (): array => [Hidden::make('pin_code')], fn (?string $pin): array => ['pin_code' => $pin]],
        'a secret' => ['redact', 'pin_code', fn (): array => [Hidden::make('pin_code')], fn (?string $pin): array => ['pin_code' => $pin]],
        'a secret the tool accepts, which no answer shows' => ['accept_secrets', 'meta.password', fn (): array => [TextInput::make('password')->password()], fn (?string $pin): array => ['password' => $pin]],
        'a password by another name' => ['accept_secrets', 'meta.word', fn (): array => [TextInput::make('word')->password()], fn (?string $pin): array => ['word' => $pin]],
    ]);

    it('takes nothing for a group whatever a password an answer brings into it holds', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), Section::make()->statePath('meta')->schema(fn (Get $get): array => [TextInput::make('note'), ...($get('title') === 'Bus' ? [TextInput::make('pin')->password()] : [])])]);
        $answers = array_map(function (?string $pin): bool {
            $this->expense->update(['title' => 'Taxi', 'meta' => ['note' => null, 'pin' => $pin]]);

            return ($this->save)(['title' => 'Bus', 'meta' => null])->isError;
        }, [null, 'hunter2']);

        expect($answers[0])->toBe($answers[1]);
    });

    it('says what a group takes, and a name as it is', function (): void {
        ($this->serve)(fn (): array => [Section::make()->statePath('meta')->schema([TextInput::make('note')]), Repeater::make('lines')->schema([TextInput::make('name')])]);
        $this->expense->update(['lines' => [['name' => 'Pen', 'a.b' => 'p1']]]);

        expect(($this->save)(['meta' => null])->structured['errors']['meta'][0] ?? '')->toBe('[meta] is a group of fields: send the ones to change inside it, such as [meta.note], or leave it out.')
            ->and(($this->save)(['lines' => [['name' => 'Cap']]])->structured['errors']['lines'][0] ?? '')->toContain('[a.b]')
            ->and(($this->save)(['lines' => [['name' => 'Pen', 'a.b' => 'p1', 'c.d' => 'x']]])->structured['errors'] ?? [])->toBe(['lines.0.c.d' => ['This form has no [c.d] field an agent can fill.']]);
    });

    it('refuses nothing for a group with a list in it, whatever the items hold', function (?string $pin): void {
        config()->set('mcp-bridge.security.withhold', ['meta.rows.pin_code']);
        ($this->serve)(fn (): array => [Section::make()->statePath('meta')->schema([TextInput::make('note'), Repeater::make('rows')->schema([TextInput::make('label'), Hidden::make('pin_code')])])]);
        $this->expense->update(['meta' => ['note' => null, 'rows' => [['label' => null, 'pin_code' => $pin]]]]);

        expect(($this->save)(['meta' => null])->isError)->toBeTrue();
    })->with([null, 'hunter2']);

    it('refuses nothing for a group that holds what an agent is shown', function (Closure $field, mixed $value): void {
        ($this->serve)(fn (): array => [Section::make()->statePath('meta')->schema([TextInput::make('note'), $field()])]);
        $this->expense->update(['meta' => ['note' => null, 'more' => $value]]);

        expect(($this->save)(['meta' => null])->isError)->toBeTrue()
            ->and($this->expense->refresh()->meta)->toEqual(['note' => null, 'more' => $value]);
    })->with([
        'a text' => [fn (): TextInput => TextInput::make('more'), 'Late'],
        'one it cannot change' => [fn (): TextInput => TextInput::make('more')->disabled()->dehydrated(), 'Late'],
        'a list' => [fn (): Repeater => Repeater::make('more')->schema([TextInput::make('name')]), [['name' => null]]],
    ]);

    it('answers a right guess at what no tool shows as a wrong one', function (array $settings, array $withhold, Closure $fields, Closure $line, bool $isWhole): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name'), ...$fields()])], $settings);
        config()->set('mcp-bridge.sources.filament.resources', [ExpenseResource::class => ['withhold' => $withhold]]);
        $answers = array_map(function (?string $guess) use ($line): array {
            $this->expense->update(['lines' => $lines = [['key' => 'k1', 'name' => 'Pen', ...$line('hunter2')]]]);
            $result = ($this->save)(['lines' => [['name' => 'Pen', ...($guess === null ? [] : $line($guess))]]]);

            return [$result->structured['errors'] ?? [], $this->expense->refresh()->lines == $lines, str_contains((string) json_encode(($this->trail)()), 'hunter')];
        }, ['hunter2', 'hunter3', null]);

        expect($answers[0])->toBe($answers[1])
            ->and($answers[0][0])->not->toBe([])
            ->and([$answers[0][1], $answers[0][2], $answers[2][1]])->toBe([true, false, true])
            // Left out, it is lost with the list where an agent can fill it, and stays where none can.
            ->and($answers[2][0] === [])->toBe(! $isWhole);
    })->with([
        'a secret the tool accepts' => [['accept_secrets' => ['lines.api_token']], [], fn (): array => [TextInput::make('api_token')], fn (string $value): array => ['api_token' => $value], true],
        'a password it accepts' => [['accept_secrets' => ['lines.word']], [], fn (): array => [TextInput::make('word')->password()], fn (string $value): array => ['word' => $value], true],
        'in a group' => [['accept_secrets' => ['lines.api_token.label']], [], fn (): array => [TextInput::make('api_token.label')], fn (string $value): array => ['api_token' => ['label' => $value]], true],
        'in a block' => [['accept_secrets' => ['lines.blocks.api_token']], [], fn (): array => [Builder::make('blocks')->blocks([Block::make('fare')->schema([TextInput::make('api_token')])])], fn (string $value): array => ['blocks' => [['type' => 'fare', 'data' => ['api_token' => $value]]]], true],
        'in a list' => [['accept_secrets' => ['lines.stops.api_token']], [], fn (): array => [Repeater::make('stops')->schema([TextInput::make('api_token')])], fn (string $value): array => ['stops' => [['api_token' => $value]]], true],
        'one it accepts that is disabled' => [['accept_secrets' => ['lines.api_token']], [], fn (): array => [TextInput::make('api_token')->disabled()->dehydrated()], fn (string $value): array => ['api_token' => $value], false],
        'what the resource withholds' => [[], ['lines.*.salary'], fn (): array => [TextInput::make('salary')], fn (string $value): array => ['salary' => $value], true],
        'what it withholds and the form disables' => [[], ['lines.*.salary'], fn (): array => [TextInput::make('salary')->disabled()->dehydrated()], fn (string $value): array => ['salary' => $value], false],
        'what it withholds and the form hides' => [[], ['lines.*.salary'], fn (): array => [Hidden::make('salary')], fn (string $value): array => ['salary' => $value], false],
        'what it withholds and the form has no field for' => [[], ['lines.*.salary'], fn (): array => [], fn (string $value): array => ['salary' => $value], false],
        'what it withholds by its name alone' => [[], ['salary'], fn (): array => [TextInput::make('salary')], fn (string $value): array => ['salary' => $value], true],
        'inside what the form has no field for' => [[], ['lines.*.pay.*.sum'], fn (): array => [], fn (string $value): array => ['pay' => [['sum' => $value]]], false],
    ]);

    it('answers a right guess at a field outside a list that no tool shows as a wrong one', function (Closure $field, string $as): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), $field()]);
        config()->set('mcp-bridge.sources.filament.resources', [ExpenseResource::class => ['withhold' => [$as]]]);
        $this->expense->update(['answer' => 'hunter2']);
        [$right, $wrong] = array_map(fn (string $guess): ToolResult => ($this->save)(['title' => 'Bus', 'answer' => $guess]), ['hunter2', 'hunter3']);

        expect([$right->isError, $right->text])->toBe([true, $wrong->text])
            ->and($this->expense->refresh()->title)->toBe('Taxi');
    })->with([
        'a disabled one' => [fn (): TextInput => TextInput::make('answer')->disabled()->dehydrated(), 'answer'],
        'by its path in an answer' => [fn (): TextInput => TextInput::make('answer')->disabled()->dehydrated(), 'data.answer'],
        'a Hidden one' => [fn (): Hidden => Hidden::make('answer'), 'answer'],
    ]);

    it('takes a list with a secret the tool accepts where the record has no items', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('api_token')])], ['accept_secrets' => ['lines.api_token']]);
        $lines = [['name' => 'Pen', 'api_token' => 't1']];

        expect(($this->save)(['lines' => $lines])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual($lines)
            ->and(($this->create)(['title' => 'Bus', 'lines' => $lines])->structured['errors'] ?? [])->toBe([])
            ->and(Expense::query()->latest('id')->firstOrFail()->lines)->toEqual($lines);
    });

    it('keeps what the resource withholds with an item an agent changes', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name'), TextInput::make('cost')->disabled()->dehydrated()])]);
        config()->set('mcp-bridge.sources.filament.resources', [ExpenseResource::class => ['withhold' => ['lines.*.cost']]]);
        $this->expense->update(['lines' => [['key' => 'k1', 'name' => 'Pen', 'cost' => '3'], ['key' => 'k2', 'name' => 'Ink', 'cost' => '5']]]);

        expect(($this->save)(['lines' => [['key' => 'k2', 'name' => 'Cap'], ['key' => 'k1', 'name' => 'Pen']]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual([['key' => 'k2', 'name' => 'Cap', 'cost' => '5'], ['key' => 'k1', 'name' => 'Pen', 'cost' => '3']])
            // And is not named where it would be lost.
            ->and(($this->save)(['lines' => [['name' => 'Hat']]])->text)->not->toContain('cost');
    });

    it('is not sent back where a block in it holds a name no agent answers', function (): void {
        config()->set('mcp-bridge.security.withhold', ['blocks.pin']);
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), Builder::make('blocks')->blocks([Block::make('fare')->schema([TextInput::make('label')])])])]);
        $line = fn (string $pin): array => ['name' => 'Pen', 'blocks' => [['type' => 'fare', 'data' => ['label' => 'A', 'pin' => $pin]]]];
        $this->expense->update(['lines' => [$line('hunter2')]]);
        [$right, $wrong] = array_map(fn (string $pin): array => [($this->save)(['lines' => [$line($pin)]])->structured['errors'] ?? [], json_encode(($this->trail)())], ['hunter2', 'hunter3']);

        expect($right[0])->toBe($wrong[0])->not->toBe([])
            ->and($right[1].$wrong[1])->not->toContain('hunter');
    });

    it('tells two items apart by what no field holds, whatever the rest of them reads as', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), Hidden::make('stamp')])]);
        $line = fn (string $name, int $of): array => ['name' => $name, 'ref' => "r{$of}", 'stamp' => "s{$of}"];
        $this->expense->update(['lines' => [$line('Pen', 1), $line('Ink', 2)]]);

        expect(($this->save)(['lines' => [['name' => 'Ink', 'ref' => 'r1'], ['name' => 'Pen', 'ref' => 'r2']]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual([$line('Ink', 1), $line('Pen', 2)]);
    });

    it('is what a hook had set, though no field holds it', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->addable(false)->deletable(false)->reorderable(false)->schema([
            TextInput::make('note'), TextInput::make('memo')->disabled(fn (Get $get): bool => $get('open') !== true)->dehydrated(),
        ])]);
        $this->expense->update(['lines' => [['note' => 'red', 'memo' => 'm', 'open' => true]]]);

        expect(($this->save)(['lines' => [['note' => 'blue', 'memo' => 'n']]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual([['note' => 'blue', 'memo' => 'n', 'open' => true]]);
    });

    it('is nothing to lose where it was saved before its list had such a field', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([Hidden::make('key')->default(fn (): string => (string) Str::uuid()), TextInput::make('name')])]);

        foreach ([$this->save, $this->adjust] as $call) {
            $this->expense->refresh()->update(['lines' => [['name' => 'Pen'], ['name' => 'Ink']]]);

            expect($call(['lines' => [['name' => 'Cap'], ['name' => 'Ink'], ['name' => 'Bag']]])->structured['errors'] ?? [])->toBe([])
                ->and(array_column($this->expense->refresh()->lines, 'name'))->toBe(['Cap', 'Ink', 'Bag']);
        }
    });

    it('is what an action\'s list was told to start with, and not what its form made up', function (Closure $default, ?string $own): void {
        $form = fn (): array => [Repeater::make('lines')->default($default)->schema([
            Hidden::make('key')->default(fn (): string => (string) Str::uuid()), TextInput::make('name')->default('Pen'),
            Repeater::make('stops')->default([['city' => 'Cairo']])->schema([Hidden::make('uid')->default(fn (): string => (string) Str::uuid()), TextInput::make('city')]),
        ])];
        ($this->serve)($form);
        ExpenseResource::$actions = fn (): array => [Action::make('adjust')->schema(fn (?Expense $record): array => $form())->action(fn (array $data, Expense $record) => $record->update($data))];
        $this->refreshMcpTools();
        $this->expense->update(['lines' => $lines = [['key' => 'k1', 'name' => 'Pen', 'stops' => [['uid' => 'u1', 'city' => 'Cairo']]]]]);
        $errors = ($this->adjust)(['lines' => [['name' => 'Ink', 'stops' => []], ['name' => 'Cap', 'stops' => []]]])->structured['errors'] ?? [];

        expect($own === null ? $errors : last($errors)[0])->{$own === null ? 'toBe' : 'toContain'}($own ?? [])
            ->and(array_column($this->expense->refresh()->lines, 'name'))->toBe($own === null ? ['Ink', 'Cap'] : ['Pen']);

        // In a list of an item that is known as well.
        if ($own !== null) {
            expect(last(($this->adjust)(['lines' => [['key' => 'k1', 'name' => 'Ink']]])->structured['errors'] ?? [['']])[0])->toContain('[stops]')
                ->and($this->expense->refresh()->lines)->toBe($lines);
        }
    })->with([
        'the record\'s' => [fn (Expense $record): array => $record->lines, '[key]'],
        'one of its own' => [fn (): array => [['name' => 'Taxi'], ['name' => 'Food', 'stops' => [['city' => 'Giza']]]], null],
        'nothing' => [fn (): array => [[]], null],
    ]);

    it('is not told by its place where each can be moved and what is hidden locks another', function (Closure $list, Closure $lock, string $price): void {
        ($this->serve)(fn (): array => [$list(Repeater::make('lines')->schema([
            Hidden::make('key'), TextInput::make('name'), TextInput::make('price')->disabled($lock)->dehydrated(),
        ]))]);
        $this->expense->update(['lines' => $lines = [['key' => 'k1', 'name' => 'Pen', 'price' => '100'], ['key' => 'k2', 'name' => 'Ink', 'price' => $price]]]);
        $sent = [['name' => 'Ink 2', 'price' => '100'], ['name' => 'Pen 2', 'price' => '100']];

        expect(($this->save)(['lines' => $sent])->structured['errors']['lines'][0] ?? '')->toContain('[key]')
            ->and($this->expense->refresh()->lines)->toBe($lines)
            // With its key each is known, wherever it is.
            ->and(($this->save)(['lines' => $sent = [['key' => 'k2', 'name' => 'Ink 2', 'price' => $price], ['key' => 'k1', 'name' => 'Pen 2', 'price' => '100']]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe($sent);
    })->with([
        'none can be added' => [fn (Repeater $list): Repeater => $list->addable(false)],
        'none can be deleted' => [fn (Repeater $list): Repeater => $list->deletable(false)],
    ])->with([
        'each' => [fn (Get $get): bool => $get('key') !== null, '100'],
        'one of them' => [fn (Get $get): bool => $get('key') === 'k1', '200'],
    ]);

    it('is told by what one of them has locked, wherever that one was', function (): void {
        $line = [Hidden::make('locked'), TextInput::make('name'), TextInput::make('price')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()];
        $of = fn (?bool $locked, string $name, string $price): array => [...($locked === null ? [] : ['locked' => $locked]), 'name' => $name, 'price' => $price];
        ($this->serve)(fn (): array => [Repeater::make('lines')->addable(false)->schema($line)]);
        $this->expense->update(['lines' => [$of(false, 'Pen', '1'), $of(false, 'Ink', '2'), $of(true, 'Cap', '3')]]);

        expect(($this->save)(['lines' => [$of(null, 'Cap 2', '3'), $of(null, 'Pen 2', '9')]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe([$of(true, 'Cap 2', '3'), $of(false, 'Pen 2', '9')]);

        // And among blocks of another type.
        ($this->serve)(fn (): array => [Builder::make('lines')->addable(false)->deletable(false)->blocks([Block::make('note')->schema([TextInput::make('text')]), Block::make('line')->schema($line)])]);
        [$note, $block] = [fn (string $text): array => ['type' => 'note', 'data' => ['text' => $text]], fn (mixed ...$is): array => ['type' => 'line', 'data' => $of(...$is)]];
        $this->expense->update(['lines' => [$note('A'), $block(true, 'Cap', '3'), $block(false, 'Pen', '1'), $note('B')]]);

        expect(($this->save)(['lines' => [$block(null, 'Cap 2', '3'), $note('A'), $note('B'), $block(null, 'Pen 2', '9')]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe([$block(true, 'Cap 2', '3'), $note('A'), $note('B'), $block(false, 'Pen 2', '9')]);
    });

    it('is told by what one of them has locked, though an answer locks the one in its place as well', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->addable(false)->deletable(false)->schema([
            Hidden::make('locked'), TextInput::make('category'), TextInput::make('name'),
            TextInput::make('price')->disabled(fn (Get $get): bool => $get('locked') || $get('category') === 'trade')->dehydrated(),
        ])]);
        $of = fn (bool $locked, string $category, string $name, string $price): array => ['locked' => $locked, 'category' => $category, 'name' => $name, 'price' => $price];
        $this->expense->update(['lines' => [$of(true, 'retail', 'Cap', '3'), $of(false, 'retail', 'Pen', '9'), $of(false, 'retail', 'Ink', '7')]]);
        $lines = [$of(false, 'trade', 'Pen 2', '9'), $of(true, 'retail', 'Cap 2', '3'), $of(false, 'retail', 'Ink 2', '7')];

        expect(($this->save)(['lines' => array_map(fn (array $line): array => array_diff_key($line, ['locked' => true]), $lines)])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe($lines);
    });

    it('is told by what one of them has locked, though its own answers lock it as well', function (Closure $isLocked): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->addable(false)->deletable(false)->schema([Hidden::make('locked'), TextInput::make('kind'), TextInput::make('name'), TextInput::make('price')->disabled($isLocked)->dehydrated()])]);
        $of = fn (bool $locked, string $kind, string $name, string $price): array => ['locked' => $locked, 'kind' => $kind, 'name' => $name, 'price' => $price];
        $this->expense->update(['lines' => [$of(true, 'trade', 'Cap', '3'), $of(false, 'retail', 'Pen', '9'), $of(false, 'retail', 'Ink', '7')]]);
        $now = [$of(false, 'trade', 'Pen 2', '9'), $of(true, 'retail', 'Cap 2', '3'), $of(false, 'retail', 'Ink 2', '7')];

        expect(($this->save)(['lines' => array_map(fn (array $line): array => Arr::except($line, 'locked'), $now)])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toEqual($now);
    })->with([
        'by one of them' => [fn (Get $get): bool => $get('locked') || $get('kind') === 'trade'],
        'by all but one, and by none' => [fn (Get $get): bool => $get('locked') || $get('kind') !== 'retail'],
    ]);

    it('is told by what one of them has locked, though the one in its place does not show it', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->addable(false)->schema([
            Hidden::make('locked'), TextInput::make('name'), Toggle::make('is_priced'),
            TextInput::make('price')->visible(fn (Get $get): bool => (bool) $get('is_priced'))->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated(),
        ])]);
        $pen = ['name' => 'Pen', 'is_priced' => false];
        $cap = fn (string $name): array => ['name' => $name, 'is_priced' => true, 'price' => '3'];
        $this->expense->update(['lines' => [['locked' => false, ...$pen], ['locked' => false, 'name' => 'Ink', 'is_priced' => true, 'price' => '2'], ['locked' => true, ...$cap('Cap')]]]);

        expect(($this->save)(['lines' => [$pen, $cap('Cap 2')]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe([['locked' => false, ...$pen], ['locked' => true, ...$cap('Cap 2')]]);
    });

    it('is read as it was with nothing for a field it does not show, whatever the record still has there', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'), TextInput::make('name'), Toggle::make('is_noted'), TextInput::make('note')->visible(fn (Get $get): bool => (bool) $get('is_noted')),
        ])]);
        $this->expense->update(['lines' => [['key' => 'k1', 'name' => 'Pen', 'is_noted' => false, 'note' => 'stale']]]);

        expect(($this->save)(['lines' => [['name' => 'Pen', 'is_noted' => false, 'note' => null]]])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines[0]['key'])->toBe('k1');
    });

    it('is nobody\'s where the list in it is as the form started it', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title')]);
        ExpenseResource::$actions = fn (): array => [
            Action::make('adjust')->schema([Repeater::make('lines')->schema([
                Hidden::make('key')->default(fn (): string => (string) Str::uuid()),
                Repeater::make('stops')->schema([Hidden::make('uid')->default(fn (): string => (string) Str::uuid()), TextInput::make('city')]),
            ])])->action(fn (array $data, Expense $record) => $record->update($data)),
        ];
        $this->refreshMcpTools();
        $result = $this->callMcpTool('filament_adjust_expense', ['id' => $this->expense->id, 'lines' => [['stops' => [['city' => 'Cairo'], ['city' => 'Giza']]], ['stops' => [['city' => 'Luxor']]]]], $this->agent);

        expect($result->isError)->toBeFalse($result->text)
            ->and(array_map(fn (array $one): array => array_column($one['stops'], 'city'), $this->expense->refresh()->lines))->toBe([['Cairo', 'Giza'], ['Luxor']]);
    });

    it('is the one in its place where none can be moved and none was added or deleted, though another is nearer', function (bool $addable, bool $deletable): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->addable($addable)->deletable($deletable)->reorderable(false)->schema([
            TextInput::make('name')->afterStateUpdated(fn (Set $set) => $set('open', true)), TextInput::make('note'),
            TextInput::make('memo')->disabled(fn (Get $get): bool => $get('open') !== true)->dehydrated(),
        ])]);
        $this->expense->update(['lines' => [['name' => 'Pen', 'note' => 'red', 'memo' => 'm'], ['name' => 'Book', 'note' => 'blue', 'memo' => 'n']]]);
        // Its new name opens its memo, and its note is what the other had.
        $lines = [['name' => 'Cap', 'note' => 'blue', 'memo' => 'a'], ['name' => 'Bag', 'note' => 'red', 'memo' => 'b']];

        expect(($this->save)(['lines' => $lines])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe(array_map(fn (array $line): array => [...$line, 'open' => true], $lines));
    })->with(['neither' => [false, false], 'one could be added' => [true, false], 'one could be deleted' => [false, true]]);

    it('is taken where nobody deletes one, once what its answers opened is sent', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->deletable(false)->schema([
            Hidden::make('key'), TextInput::make('name'), Toggle::make('locked'),
            TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated(),
        ])]);
        $line = fn (string $name, ?string $rate, bool $locked, ?string $key = null): array => ['key' => $key, 'name' => $name, 'locked' => $locked, 'rate' => $rate];
        $this->expense->update(['lines' => $lines = [$line('Book', '100', true), $line('Pen', '50', true)]]);
        $sent = [['name' => 'Cap', 'locked' => false], ['name' => 'Bag', 'locked' => false]];
        $cleared = array_map(fn (array $one): array => [...$one, 'rate' => null], $sent);

        // Whose rate each had is nobody's to say, so neither is dropped without a word.
        expect(($this->save)(['lines' => $sent])->structured['errors']['lines'][0] ?? '')->toContain('[rate]')
            ->and($this->expense->refresh()->lines)->toBe($lines)
            ->and(($this->save)(['lines' => $cleared])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe([$line('Cap', null, false), $line('Bag', null, false)]);

        // So would a key, which no answer opens.
        $this->expense->update(['lines' => $lines = [$line('Book', '100', true, 'k1'), $line('Pen', '50', true, 'k2')]]);
        expect(($this->save)(['lines' => $cleared])->structured['errors']['lines'][0] ?? '')->toContain('[key]')
            ->and($this->expense->refresh()->lines)->toBe($lines);
    });

    it('is a new record\'s own, though its form makes up what each starts with', function (bool $addable, bool $deletable): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->addable($addable)->deletable($deletable)->schema([
            Hidden::make('uid')->default(fn (): string => (string) Str::uuid()), Hidden::make('kind')->default('fare'), TextInput::make('name')->required(),
        ])]);

        expect(($this->create)(['title' => 'Trip', 'lines' => [['name' => 'Taxi']]])->structured['errors'] ?? [])->toBe([]);

        $lines = Expense::query()->latest('id')->firstOrFail()->lines;
        expect($lines)->toHaveCount(1)->and($lines[0])->toMatchArray(['kind' => 'fare', 'name' => 'Taxi'])->and(Str::isUuid($lines[0]['uid']))->toBeTrue();
    })->with(['none can be deleted' => [true, false], 'none can be added' => [false, true], 'neither' => [false, false]]);

    it('goes back as it was read with a list of its own that holds keys and values or single ones', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'), TextInput::make('part'), TextInput::make('price')->disabled()->dehydrated(), TextInput::make('note')->disabled()->dehydrated(false),
            Repeater::make('of')->schema([KeyValue::make('tags')]), Repeater::make('codes')->simple(TextInput::make('code')),
        ])]);
        $line = fn (string $key, string $colour, string $code): array => ['key' => $key, 'part' => 'A', 'price' => '5', 'of' => [['tags' => ['colour' => $colour]]], 'codes' => [$code]];
        $this->expense->update(['lines' => [[...$line('k1', 'red', 'x'), 'note' => 'kept'], $line('k2', 'blue', 'x'), $line('k3', 'blue', 'y')]]);
        $lines = [[...$line('k1', 'red', 'x'), 'note' => 'kept'], [...$line('k2', 'blue', 'x'), 'part' => 'B'], $line('k3', 'blue', 'y')];

        expect(($this->save)(['lines' => $lines])->structured['errors'] ?? [])->toBe([]);

        $this->expense->update(['lines' => $lines = [$line('k1', 'red', 'x'), $line('k2', 'blue', 'x'), $line('k3', 'blue', 'y')]]);
        expect(($this->save)(['lines' => array_map(fn (array $one): array => array_diff_key($one, ['key' => true]), [$lines[2], $lines[1]])])->structured['errors'] ?? [])->toBe([])
            ->and(array_column($this->expense->refresh()->lines, 'key'))->toBe(['k3', 'k2']);
    });

    it('takes nothing from one that is nearer to it', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'), TextInput::make('name'), TextInput::make('note'), TextInput::make('seat'), TextInput::make('price')->default('5')->disabled()->dehydrated(),
            Toggle::make('locked'), TextInput::make('tax')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated(),
        ])]);
        $line = fn (?string $key, string $name, string $note, string $seat, bool $locked = false, ?string $tax = null): array => ['key' => $key, 'name' => $name, 'note' => $note, 'seat' => $seat, 'price' => '5', 'locked' => $locked, 'tax' => $tax];

        $this->expense->update(['lines' => [$line('k1', 'Pen', 'red', '1', false, '1'), $line('k2', 'Book', 'blue', '1', true, '1'), $line('k3', 'Cap', 'green', '1', true, '2')]]);
        // The first is as it was, and could be any of them by its price.
        $sent = [$line(null, 'Pen', 'red', '1', false, '1'), $line(null, 'Pen', 'red', '1', true, '1')];

        expect(($this->save)(['lines' => array_map(fn (array $line): array => array_diff_key($line, ['key' => true]), $sent)])->structured['errors'] ?? [])->toBe([])
            ->and(array_column($this->expense->refresh()->lines, 'key'))->toBe(['k1', 'k2']);
    });

    it('has a list whose items keep what is theirs only where nobody can take it for another\'s', function (array $own, array $sent, ?string $names): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            ...($own === [] ? [] : [Hidden::make('key'), TextInput::make('tag')->disabled()->dehydrated()]),
            TextInput::make('part'),
            Repeater::make('of')->schema([Hidden::make('key'), TextInput::make('name'), TextInput::make('price')->disabled()->dehydrated()]),
        ])]);
        $lines = [];

        foreach (['A' => ['k1', 'book'], 'B' => ['k2', 'pen']] as $part => [$key, $name]) {
            $lines[] = [...($own === [] ? [] : ['key' => "o{$part}", 'tag' => 'T']), 'part' => $part, 'of' => [['key' => $key, 'name' => $name, 'price' => '5']]];
        }

        $this->expense->update(['lines' => $lines]);
        $result = ($this->save)(['lines' => [[...$own, 'part' => 'C', 'of' => [$sent]]]]);

        expect($result->structured['errors']['lines'][0] ?? '')->toContain($names ?? '')
            ->and($result->isError)->toBe($names !== null, $result->text)
            ->and($names === null ? $this->expense->refresh()->lines[0]['of'][0]['key'] : $this->expense->refresh()->lines)->toBe($names === null ? 'k2' : $lines);
    })->with([
        'two that hold nothing else' => [[], ['name' => 'ink', 'price' => '5'], '[of.key]'],
        'two with the same tag' => [['tag' => 'T'], ['name' => 'ink', 'price' => '5'], '[key, of.key]'],
        'one whose item is named by its key' => [[], ['key' => 'k2', 'name' => 'ink', 'price' => '5'], null],
    ]);

    it('is new with a list of its own that says all of what those there had, and not with one that leaves some out', function (array $of, ?string $names): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('part'),
            Repeater::make('of')->schema([TextInput::make('name'), Toggle::make('locked'), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()]),
        ])]);
        $this->expense->update(['lines' => $lines = [['part' => 'A', 'of' => [['name' => 'x', 'locked' => true, 'rate' => '1'], ['name' => 'y', 'locked' => false, 'rate' => '2'], ['name' => 'z', 'locked' => true, 'rate' => '3']]]]]);

        $result = ($this->save)(['lines' => $sent = [['part' => 'A', 'of' => $of]]]);

        expect($result->structured['errors']['lines'][0] ?? '')->toContain($names ?? '')
            ->and($result->isError)->toBe($names !== null, $result->text)
            ->and($this->expense->refresh()->lines)->toEqual($names === null ? $sent : $lines);
    })->with([
        'one fewer' => [[['name' => 'x', 'locked' => false, 'rate' => '1'], ['name' => 'z', 'locked' => false, 'rate' => '3']], null],
        'another order' => [[['name' => 'z', 'locked' => false, 'rate' => '3'], ['name' => 'y', 'locked' => false, 'rate' => '2'], ['name' => 'x', 'locked' => false, 'rate' => '1']], null],
        'none' => [[], null],
        'one without its rate' => [[['name' => 'x', 'locked' => false], ['name' => 'z', 'locked' => false, 'rate' => '3']], '[of.rate]'],
        'one that is new' => [[['name' => 'x', 'locked' => false, 'rate' => '1'], ['name' => 'new']], '[of.rate]'],
    ]);

    it('has a list of its own changed once its own answer opens it', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('part'), Toggle::make('shut'),
            Repeater::make('of')->disabled(fn (Get $get): bool => (bool) $get('shut'))->dehydrated()->schema([Hidden::make('key'), TextInput::make('name')]),
        ])]);
        $line = fn (string $part, bool $shut, string $key, string $name): array => ['part' => $part, 'shut' => $shut, 'of' => [['key' => $key, 'name' => $name]]];
        $this->expense->update(['lines' => [$line('A', true, 'k1', 'book'), $line('A', true, 'k2', 'pen')]]);
        $changed = [$line('B', false, 'k2', 'ink'), $line('A', true, 'k1', 'book')];

        expect(($this->save)(['lines' => $changed])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->lines)->toBe($changed);
    });

    it('loses no list of its own without a word', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'), TextInput::make('part'),
            Repeater::make('of')->schema([Hidden::make('key'), TextInput::make('name')]),
        ])]);
        $this->expense->update(['lines' => $lines = [['key' => 'o1', 'part' => 'A', 'of' => [['key' => 'k1', 'name' => 'book']]]]]);

        expect(($this->save)(['lines' => [['key' => 'o1', 'part' => 'B']]])->structured['errors']['lines'][0] ?? '')->toContain('[of]')
            ->and($this->expense->refresh()->lines)->toBe($lines)
            ->and(($this->save)(['lines' => [['key' => 'o1', 'part' => 'B', 'of' => []]]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe([['key' => 'o1', 'part' => 'B', 'of' => []]]);
    });

    it('has a field a person opens changed, though nobody adds or deletes one', function (string $kind): void {
        [$list, $as, $within] = $this->lists[$kind];
        $schema = [TextInput::make('name'), Toggle::make('locked')->live(), TextInput::make('rate')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated()];
        $lines = [$as(['name' => 'A', 'locked' => true, 'rate' => '100']), $as(['name' => 'B', 'locked' => true, 'rate' => '50'])];

        foreach ([
            [$lines, [['locked' => false, 'rate' => '200']]],
            [$lines, [['name' => 'C', 'locked' => false, 'rate' => '200'], ['name' => 'D']]],
            [$lines, [['locked' => false, 'rate' => '200'], ['locked' => false, 'rate' => '200']]],
            [$lines, [['name' => 'C', 'locked' => false, 'rate' => null], ['name' => 'D', 'locked' => false, 'rate' => null]]],
            // Either can be the first of them, and nothing is lost by it.
            [[$lines[0], $as(['name' => 'B', 'locked' => false, 'rate' => null])], [['name' => 'C', 'locked' => false], ['name' => 'D', 'rate' => '100']]],
        ] as [$lines, $changes]) {
            ($this->serve)(fn (): array => [$list($schema)]);
            $this->expense->update(['lines' => $lines]);
            $saved = ($this->panel)($changes, $within);

            foreach (range(0, 7) as $buttons) {
                ($this->serve)(fn (): array => [$list($schema)->addable(($buttons & 1) === 0)->deletable(($buttons & 2) === 0)->reorderable(($buttons & 4) === 0)]);
                $this->expense->update(['lines' => $lines]);
                $result = ($this->save)(['lines' => $saved]);

                expect($result->isError)->toBeFalse("{$buttons} {$result->text}")
                    ->and($this->expense->refresh()->lines)->toEqual($saved);
            }
        }
    })->with(['repeater', 'builder']);

    it('keeps nothing where it had nothing, though a new one starts with something', function (string $kind): void {
        [$list, $as, $within] = $this->lists[$kind];
        ($this->serve)(fn (): array => [$list([TextInput::make('name'), TextInput::make('price')->default('5')->disabled()->dehydrated()])->addable(false)->deletable(false)]);
        $this->expense->update(['lines' => $lines = [$as(['name' => 'A', 'price' => null])]]);
        $saved = ($this->panel)([['name' => 'C']], $within);
        $this->expense->update(['lines' => $lines]);

        expect(array_keys(($this->save)(['lines' => [$as(['name' => 'C', 'price' => '5'])]])->structured['errors'] ?? []))->toBe(["lines.0.{$within}price"])
            ->and($this->expense->refresh()->lines)->toEqual($lines)
            ->and(($this->save)(['lines' => $saved])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toEqual($saved);
    })->with(['repeater', 'builder']);

    it('takes back an item as it was read beside one that is changed', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('name'),
            KeyValue::make('tags'),
            Repeater::make('codes')->simple(TextInput::make('code')),
            TextInput::make('note')->disabled()->dehydrated(false),
        ])]);
        $this->expense->update(['lines' => [$pen = ['name' => 'Pen', 'tags' => ['colour' => 'red'], 'codes' => ['a'], 'note' => 'kept'], ['name' => 'Cap', 'tags' => ['colour' => 'blue'], 'codes' => []]]]);

        expect(($this->save)(['lines' => [$pen, ['name' => 'Hat', 'tags' => ['colour' => 'blue']]]])->structured['errors'] ?? [])->toBe([])
            ->and(array_column($this->expense->refresh()->lines, 'name'))->toBe(['Pen', 'Hat'])
            // One that is changed loses what the form does not save, so it is said.
            ->and(($this->save)(['lines' => [[...$pen, 'name' => 'Ink', 'note' => 'mine']]])->structured['errors'] ?? [])->toHaveKey('lines.0.note');
    });

    it('is known by its key though another is as near to it', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'),
            Hidden::make('code'),
            TextInput::make('name')->live(),
            TextInput::make('stop')->disabled(fn (Get $get): bool => $get('key') !== 'k1' || $get('name') !== 'Express')->dehydrated(),
        ])]);
        $this->expense->update(['lines' => [$bus = ['key' => 'k1', 'code' => 'c1', 'name' => 'Bus', 'stop' => 'Giza'], ['key' => 'k2', 'code' => 'c2', 'name' => 'Tram', 'stop' => 'Cairo']]]);

        expect(($this->save)(['lines' => [['key' => 'k1', 'name' => 'Express', 'stop' => 'Cairo']]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe([[...$bus, 'name' => 'Express', 'stop' => 'Cairo']]);
    });

    it('is a new one beside every saved one, though it says what those say as well', function (array $new): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'),
            Hidden::make('currency')->default('EGP'),
            TextInput::make('name'),
            Toggle::make('paid')->disabled()->dehydrated(),
            TextInput::make('rate')->disabled()->dehydrated(),
        ])]);
        $lines = [
            ['key' => 'k1', 'currency' => 'EGP', 'name' => 'Bus', 'paid' => false, 'rate' => null],
            ['key' => 'k2', 'currency' => 'EGP', 'name' => 'Tram', 'paid' => true, 'rate' => '20'],
        ];

        // Whether those are sent as they were, changed or by their key alone.
        foreach ([$lines, [[...$lines[0], 'name' => 'Metro'], $lines[1]], [['key' => 'k1', 'name' => 'Metro'], ['key' => 'k2', 'name' => 'Boat']]] as $sent) {
            foreach ([[...$sent, $new], [$new, ...$sent]] as $all) {
                $this->expense->update(['lines' => $lines]);

                expect(($this->save)(['lines' => $all])->isError)->toBeFalse()
                    ->and(array_map(fn (array $line): array => [$line['name'], $line['key'], $line['rate']], $this->expense->refresh()->lines))
                    ->toBe(array_map(fn (array $line): array => [$line['name'], $line['key'] ?? null, ['k1' => null, 'k2' => '20'][$line['key'] ?? ''] ?? null], $all));
            }
        }
    })->with([
        'off' => [['name' => 'Boat', 'paid' => false]],
        'empty' => [['name' => 'Boat', 'rate' => null]],
        'what a new one starts with' => [['name' => 'Boat', 'currency' => 'EGP']],
        'all of them' => [['key' => null, 'currency' => 'EGP', 'name' => 'Boat', 'paid' => false, 'rate' => null]],
    ]);

    it('keeps what it had closed though an answer outside the list opens it', function (array $sent, string $rate): void {
        ($this->serve)(fn (): array => [TextInput::make('title')->live(), Repeater::make('lines')->schema([
            Hidden::make('key'),
            TextInput::make('name'),
            TextInput::make('rate')->disabled(fn (Get $get): bool => $get('../../title') !== 'Open')->dehydrated(),
        ])]);
        $this->expense->update(['lines' => $lines = [['key' => 'k1', 'name' => 'Bus', 'rate' => '20'], ['key' => 'k2', 'name' => 'Tram', 'rate' => '30']]]);
        $saved = [[...$lines[0], 'name' => 'Boat', 'rate' => $rate], $lines[1]];

        expect(($this->save)(['title' => 'Open', 'lines' => [['name' => 'Boat', ...$sent], $lines[1]]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toBe($saved);
    })->with([
        'sent with its key alone' => [['key' => 'k1'], '20'],
        'sent as it was read' => [['key' => 'k1', 'rate' => '20'], '20'],
        'changed' => [['key' => 'k1', 'rate' => '25'], '25'],
    ]);

    it('has its buttons asked of the items as a person has them then', function (Closure $buttons, array $changes, array $taken, array $refused): void {
        $lines = [['key' => 'k1', 'name' => 'Bus', 'locked' => true], ['key' => 'k2', 'name' => 'Tram', 'locked' => false]];
        ($this->serve)(fn (): array => [$buttons(Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name'), Toggle::make('locked')->live()]))]);
        $lines[0] = [...$lines[0], ...$changes];
        $rows = ['k1' => $lines[0], 'k2' => $lines[1], 'new' => ['name' => 'Boat', 'locked' => false], 'blank' => ['name' => null, 'locked' => false]];

        foreach ([[$taken, false], [$refused, true]] as [$cases, $isRefused]) {
            foreach ($cases as $keys) {
                $this->expense->update(['lines' => [['key' => 'k1', 'name' => 'Bus', 'locked' => true], $lines[1]]]);
                $result = ($this->save)(['lines' => array_map(fn (string $key): array => $rows[$key], $keys)]);

                expect($result->isError)->toBe($isRefused, implode(' ', $keys)." {$result->text}")
                    ->and(array_column($this->expense->refresh()->lines, 'name'))->toBe($isRefused ? ['Bus', 'Tram'] : array_map(fn (string $key): ?string => $rows[$key]['name'], $keys));
            }
        }
    })->with([
        'adding once each has a name' => [fn (Repeater $list): Component => $list->addable(fn (?array $state): bool => array_filter($state ?? [], fn (array $row): bool => blank($row['name'] ?? null)) === []), [], [['k1', 'k2', 'new'], ['k1', 'k2', 'blank'], ['k1', 'k2', 'blank', 'new']], []],
        'adding up to three' => [fn (Repeater $list): Component => $list->addable(fn (?array $state): bool => count($state ?? []) < 3), [], [['k1', 'k2', 'new']], [['k1', 'k2', 'new', 'new']]],
        'deleting all but one' => [fn (Repeater $list): Component => $list->deletable(fn (?array $state): bool => count($state ?? []) > 1), [], [['k1'], ['k2']], [[]]],
        'deleting and moving once the title is another' => [fn (Repeater $list): Component => $list->deletable($isOpen = fn (Get $get): bool => $get('title') === 'Bus')->reorderable($isOpen), [], [['k1', 'k2']], [['k1'], ['k2', 'k1']]],
        'deleting and moving once none is locked' => [fn (Repeater $list): Component => $list->deletable($isOpen = fn (?array $state): bool => array_filter($state ?? [], fn (array $row): bool => (bool) ($row['locked'] ?? false)) === [])->reorderable($isOpen), ['locked' => false], [['k1'], ['k2', 'k1']], []],
        'deleting and moving while one is locked' => [fn (Repeater $list): Component => $list->deletable($isOpen = fn (?array $state): bool => array_filter($state ?? [], fn (array $row): bool => (bool) ($row['locked'] ?? false)) === [])->reorderable($isOpen), [], [['k1'], ['k2'], ['k2', 'k1']], []],
        'deleting and moving while none has a key only one has' => [fn (Repeater $list): Component => $list->deletable($isOpen = fn (?array $state): bool => ! in_array('k2', array_column($state ?? [], 'key'), true))->reorderable($isOpen), [], [['k1', 'k2']], [['k1'], ['k2'], ['k2', 'k1'], []]],
    ]);

    it('is read as the page shows it where the record keeps it in a column', function (): void {
        ExpenseResource::$infolist = fn (): array => [RepeatableEntry::make('lines')->schema([
            TextEntry::make('name'), TextEntry::make('price')->hidden(fn (TextEntry $component): bool => $component->getState() === '9'),
            TextEntry::make('note')->hidden(fn (): bool => true), RepeatableEntry::make('of')->schema([TextEntry::make('label')]),
        ]), TextEntry::make('meta.note'), TextEntry::make('meta.days.day')];
        config()->set('mcp-bridge.sources.filament.resources', [ExpenseResource::class => ['operations' => ['get'], 'scopes' => ['expenses:write'], 'abilities' => ['change-expenses']]]);
        $this->refreshMcpTools();
        $line = fn (string $name, string $price, string ...$of): array => ['name' => $name, 'price' => $price, 'note' => 'mine', 'of' => array_map(fn (string $label): array => ['label' => $label], $of)];
        // A list that no entry repeats is nothing the page shows.
        $this->expense->update(['meta' => ['note' => 'Late', 'days' => [['day' => 'Friday']]], 'lines' => [$line('Pen', '5', 'red', 'blue'), $line('Ink', '9')]]);
        $get = fn (): array => array_filter($this->callMcpTool('filament_get_expense', ['id' => $this->expense->id], $this->agent)->structured['data'], fn (mixed $value): bool => $value !== null);

        expect($get())->toBe(['id' => $this->expense->id, 'lines.name' => ['Pen', 'Ink'], 'lines.price' => ['5', null], 'lines.of.label' => [['red', 'blue'], []], 'meta.note' => 'Late']);

        $this->expense->update(['lines' => []]);

        expect($get())->toMatchArray(['lines.name' => []]);
    });

    it('is read without what a name that holds it withholds, and names none of it in a confirmation', function (array $settings, array $security): void {
        ExpenseResource::$infolist = fn (): array => [TextEntry::make('title'), TextEntry::make('meta.note'), RepeatableEntry::make('lines')->schema([TextEntry::make('name')])];
        config()->set('mcp-bridge.security.withhold', $security);
        config()->set('mcp-bridge.sources.filament.resources', [ExpenseResource::class => ['operations' => ['get'], 'scopes' => ['expenses:write'], 'abilities' => ['change-expenses'], 'withhold' => $settings]]);
        $this->refreshMcpTools();
        $this->expense->update(['lines' => [['name' => 'Pen']]]);
        $get = fn (): array => $this->callMcpTool('filament_get_expense', ['id' => $this->expense->id], $this->agent)->structured['data'];

        expect($get())->toBe(['id' => $this->expense->id, 'title' => 'Taxi'])
            ->and($this->mcpTool('filament_get_expense')->output->fields)->toBe(['id', 'title']);

        // Named since the manifest was built, it holds as well.
        config()->set('mcp-bridge.security.withhold', []);
        config()->set('mcp-bridge.sources.filament.resources.'.ExpenseResource::class.'.withhold', []);
        $this->refreshMcpTools();
        expect($get())->toHaveKeys(['lines.name', 'meta.note']);
        config()->set('mcp-bridge.security.withhold', ['data.lines', 'meta']);
        expect($get())->toBe(['id' => $this->expense->id, 'title' => 'Taxi']);
    })->with([
        'of the resource' => [['lines', 'meta'], []],
        'of security.withhold' => [[], ['lines', 'data.meta']],
    ]);

    it('is read without what is withheld inside the value of a field, and so is a confirmation', function (array $settings, array $security): void {
        ExpenseResource::$infolist = fn (): array => [TextEntry::make('title'), TextEntry::make('meta'), TextEntry::make('lines')];
        config()->set('mcp-bridge.security.withhold', $security);
        config()->set('mcp-bridge.sources.filament.resources', [ExpenseResource::class => ['operations' => ['get'], 'scopes' => ['expenses:write'], 'abilities' => ['change-expenses'], 'withhold' => $settings]]);
        ($this->serve)(fn (): array => [TextInput::make('title')], ['confirm' => true, 'preview' => ['meta', 'lines']]);
        $this->expense->update(['meta' => ['note' => 'Late', 'pin' => 'hunter2'], 'lines' => [['name' => 'Pen', 'pin' => 'hunter2']]]);
        $shown = ['meta' => ['note' => 'Late'], 'lines' => [['name' => 'Pen']]];

        expect($this->callMcpTool('filament_get_expense', ['id' => $this->expense->id], $this->agent)->structured['data'])->toBe(['id' => $this->expense->id, 'title' => 'Taxi', ...$shown])
            ->and(($this->save)(['title' => 'Bus'])->structured['confirmation']['subject'] ?? [])->toBe($shown);
    })->with([
        'by the resource' => [['meta.pin', 'lines.*.pin'], []],
        'by security.withhold' => [[], ['data.meta.pin', 'lines.pin']],
    ]);

    it('says of one that was there to send it as it was, and of a new one to leave out what no agent fills', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->deletable(false)->reorderable(false)->schema([
            TextInput::make('name'), TextInput::make('price')->disabled()->dehydrated(),
        ])]);
        $this->expense->update(['lines' => [$pen = ['name' => 'Pen', 'price' => '5']]]);

        expect(($this->save)(['lines' => [['name' => 'Ink', 'price' => '7']]])->structured['errors']['lines.0.price'][0])->toContain('send it as it was read')
            ->and(($this->save)(['lines' => [$pen, ['name' => 'Ink', 'price' => '7']]])->structured['errors']['lines.1.price'][0])->toContain('leave it out');
    });

    it('runs the hooks of what a person would have typed to put its items in another order', function (Closure $buttons, array $names, string $typed): void {
        ($this->serve)(fn (): array => [Hidden::make('answer'), $buttons(Repeater::make('lines')->schema([
            Hidden::make('key'), TextInput::make('name')->afterStateUpdated(fn (Get $get, Set $set, string $state) => $set('../../answer', $get('../../answer').$state)),
        ]))]);
        $lines = array_map(fn (string $name): array => ['key' => $name === 'Key' ? 'k1' : null, 'name' => $name], ['Pen', 'Ink', 'Key', 'Cap']);
        $this->expense->update(['answer' => '>', 'lines' => $lines]);

        expect(($this->save)(['lines' => array_map(fn (string $name): array => ['name' => $name], $names)])->structured['errors'] ?? [])->toBe([])
            ->and($this->expense->refresh()->answer)->toBe(">{$typed}")
            ->and($this->expense->lines)->toEqual(array_map(fn (string $name): array => Arr::keyBy($lines, 'name')[$name] ?? ['key' => null, 'name' => $name], $names));
    })->with([
        'behind a new one' => [fn (Repeater $list): Component => $list->reorderable(false), ['Bus', 'Pen', 'Ink', 'Key', 'Cap'], 'BusPenInkCap'],
        'around a new one' => [fn (Repeater $list): Component => $list->reorderable(false), ['Pen', 'Bus', 'Ink', 'Key'], 'BusInk'],
        'before a new one' => [fn (Repeater $list): Component => $list->reorderable(false), ['Ink', 'Key', 'Cap', 'Bus'], 'Bus'],
        'behind a new one that can be moved there' => [fn (Repeater $list): Component => $list, ['Bus', 'Pen', 'Ink', 'Key', 'Cap'], 'Bus'],
        'where nobody moves one' => [fn (Repeater $list): Component => $list->reorderable(false), ['Ink', 'Pen', 'Key', 'Cap'], 'InkPen'],
        'past one that keeps its key' => [fn (Repeater $list): Component => $list->reorderable(false), ['Pen', 'Key', 'Ink', 'Cap'], 'Ink'],
        'where one is only taken out' => [fn (Repeater $list): Component => $list->reorderable(false), ['Ink', 'Key', 'Cap'], ''],
        'where one can be moved' => [fn (Repeater $list): Component => $list, ['Ink', 'Pen', 'Key', 'Cap'], ''],
    ]);

    it('is found beside one only a hook makes one the form takes', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'),
            TextInput::make('kind')->disabled()->dehydrated(),
            TextInput::make('name')->afterStateUpdated(fn (Set $set, ?string $state) => $state === 'Express' ? $set('open', true) : null),
            TextInput::make('note')->disabled(fn (Get $get): bool => $get('open') !== true),
            TextInput::make('seat'),
            TextInput::make('stop')->disabled(fn (Get $get): bool => $get('kind') === 'late' && $get('name') !== 'Tram')->dehydrated(),
            TextInput::make('price')->disabled()->dehydrated(),
        ])]);
        $line = fn (string $key, string $kind, string $name, string $seat, string $price): array => ['key' => $key, 'kind' => $kind, 'name' => $name, 'note' => null, 'seat' => $seat, 'stop' => 'Giza', 'price' => $price];
        $this->expense->update(['lines' => [$line('k1', 'trip', 'Tea', '1', '7'), $line('k2', 'late', 'Tram', '2', '5'), $line('k3', 'trip', 'Boat', '3', '5')]]);

        $result = ($this->save)(['lines' => [
            ['name' => 'Express', 'seat' => '1', 'note' => 'mine', 'price' => '7'],
            ['kind' => 'trip', 'name' => 'Bus', 'seat' => '2', 'stop' => 'Cairo', 'price' => '5'],
        ]]);

        expect($result->isError)->toBeFalse($result->text)
            ->and(array_column($this->expense->refresh()->lines, 'key'))->toBe(['k1', 'k3']);
    });

    it('is one of two as near to it though only a hook makes it one the form takes', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->deletable(false)->schema([
            TextInput::make('name')->afterStateUpdated(fn (Set $set) => $set('open', true)),
            TextInput::make('memo')->disabled(fn (Get $get): bool => $get('open') !== true)->dehydrated(),
        ])]);
        $this->expense->update(['lines' => [['name' => 'Bus', 'memo' => null], ['name' => 'Bus', 'memo' => 'late']]]);

        expect(($this->save)(['lines' => $lines = [['name' => 'Tram', 'memo' => 'new'], ['name' => 'Boat', 'memo' => 'old']]])->structured['errors'] ?? [])->toBe([])
            ->and(array_map(fn (array $line): array => Arr::only($line, ['name', 'memo']), $this->expense->refresh()->lines))->toBe($lines);
    });

    it('loses nothing of the others for an item that only a hook makes one the form takes', function (Closure $title, Closure $name): void {
        ($this->serve)(fn (): array => [$title(), Repeater::make('lines')->schema([
            Hidden::make('key'),
            Hidden::make('kind'),
            $name(),
            TextInput::make('note')->disabled(fn (Get $get): bool => $get('../../title') !== 'Open' && $get('open') !== true),
            TextInput::make('seat'),
            TextInput::make('stop')->disabled(fn (Get $get): bool => $get('kind') === 'late' && $get('name') !== 'Tram')->dehydrated(),
            TextInput::make('price')->default('5')->disabled()->dehydrated(),
        ])]);
        $line = fn (string $key, ?string $kind, string $name, string $seat): array => ['key' => $key, 'kind' => $kind, 'name' => $name, 'note' => null, 'seat' => $seat, 'stop' => 'Giza', 'price' => '5'];
        $this->expense->update(['lines' => [$line('k1', null, 'Tea', '1'), $line('k2', 'late', 'Tram', '2'), $line('k3', 'trip', 'Boat', '3')]]);

        $result = ($this->save)(['title' => 'Bus', 'lines' => [
            ['key' => 'k1', 'name' => 'Ink', 'note' => 'mine', 'price' => '5'],
            ['kind' => 'trip', 'name' => 'Bus', 'seat' => '2', 'stop' => 'Cairo', 'price' => '5'],
        ]]);

        expect($result->isError)->toBeFalse($result->text)
            ->and(array_column($this->expense->refresh()->lines, 'key'))->toBe(['k1', 'k3'])
            // Nor is it that one twice.
            ->and(($this->save)(['title' => 'Bus', 'lines' => [
                ['key' => 'k1', 'name' => 'Pen', 'note' => 'mine', 'price' => '5'],
                ['key' => 'k1', 'name' => 'Cap', 'seat' => '9', 'note' => 'mine', 'price' => '5'],
            ]])->isError)->toBeTrue()
            ->and(array_column($this->expense->refresh()->lines, 'key'))->toBe(['k1', 'k3']);
    })->with([
        'its own' => [fn (): Component => TextInput::make('title'), fn (): Component => TextInput::make('name')->afterStateUpdated(fn (Set $set) => $set('open', true))],
        'one of another field' => [fn (): Component => TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('title', 'Open')), fn (): Component => TextInput::make('name')],
    ]);

    it('loses nothing of its items without a word where none can be deleted', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->deletable(false)->schema([Hidden::make('key'), TextInput::make('name'), TextInput::make('price')->disabled()->dehydrated()])]);
        $this->expense->update(['lines' => $lines = [['key' => 'k1', 'name' => 'A', 'price' => '5'], ['key' => 'k2', 'name' => 'B', 'price' => '5']]]);

        expect(($this->save)(['lines' => [['name' => 'C', 'price' => '5'], ['name' => 'D', 'price' => '5']]])->structured['errors'] ?? [])->toHaveKey('lines')
            ->and($this->expense->refresh()->lines)->toBe($lines);
    });
});

describe('a confirmation', function (): void {
    beforeEach(function (): void {
        $drop = fn (): bool => Expense::query()->where('title', 'Old')->delete() > 0;
        ($this->serve)(fn (): array => [
            TextInput::make('title')->afterStateUpdated($drop),
            Repeater::make('lines')->schema([TextInput::make('name')->afterStateUpdated($drop), TextInput::make('pin')->password()])->afterStateUpdated($drop),
            TextInput::make('answer')->readOnly()->visible(fn (Get $get): bool => $get('title') === 'Bus'),
        ], ['confirm' => true, 'accept_secrets' => ['lines.pin']]);
        Expense::query()->create(['title' => 'Old']);
        $this->old = fn (): int => Expense::query()->where('title', 'Old')->count();
    });

    it('runs no hook of the form before the person agrees', function (): void {
        foreach (['filament_save_expense' => fn (array $sent): array => $sent, 'filament_adjust_expense' => fn (array $sent): array => ['data' => $sent]] as $tool => $as) {
            $sent = ['id' => $this->expense->id, ...$as(['title' => 'Bus', 'lines' => [['name' => 'Pen']]])];
            $asked = $this->callMcpTool($tool, $sent, $this->agent);

            $before = ($this->old)();
            $done = $this->callMcpTool($tool, $sent, $this->agent, $asked->structured['confirmation']['handle'] ?? null);

            expect($asked->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED')
                ->and($before)->toBe(1)
                ->and($done->isError)->toBeFalse($done->text)
                ->and(($this->old)())->toBe(0);

            Expense::query()->create(['title' => 'Old']);
            $this->expense->refresh()->update(['title' => 'Taxi', 'lines' => []]);
        }
    });

    it('is not asked for an answer that is refused whatever the person says', function (): void {
        config()->set('mcp-bridge.security.fill_from_auth', ['meta.owner']);
        ($this->serve)(fn (): array => [
            TextInput::make('title'),
            Group::make(fn (Get $get): array => [TextInput::make('note'), TextInput::make('owner'), ...($get('title') === 'Bring' ? [FileUpload::make('photo'), TextInput::make('seat')] : [])])->statePath('meta'),
            Repeater::make('lines')->schema([TextInput::make('name')]),
        ], ['confirm' => true, 'withhold_input' => ['meta.seat']]);
        $this->expense->update(['lines' => [['name' => 'Pen']]]);

        foreach (['meta.photo' => ['meta' => ['photo' => 'a.pdf']], 'meta.seat' => ['meta' => ['seat' => '4A']], 'lines' => ['lines' => [['name' => 'Pen'], 'Ink']]] as $path => $sent) {
            expect(($this->save)(['title' => 'Bring', ...$sent])->structured['errors'] ?? [])->toHaveKey($path);
        }

        // Of the wrong shape, it is no list the form could be asked about.
        expect(($this->save)(['lines' => 'hunter2'])->structured['errors'] ?? [])->toHaveKey('lines')
            ->and(json_encode(($this->trail)()))->not->toContain('hunter2')
            ->and(($this->save)(['lines' => null])->structured['errors'] ?? [])->toHaveKey('lines');

        expect(($this->adjust)(['meta' => ['owner' => 99]])->structured['errors'] ?? [])->toHaveKey('data.meta.owner')
            ->and(($this->save)(['title' => 'Bring', 'meta' => ['note' => 'Paid']])->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED');
    });

    it('is asked for though an answer may yet be refused, and what that one holds is not written down', function (): void {
        $asked = ($this->save)(['title' => 'Bus', 'lines' => [['name' => 'Pen', 'secrt' => 'hunter2', '123' => 'hunter2', '456' => ['note' => 'hunter2']]]]);

        expect($asked->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED')
            ->and(json_encode(($this->trail)()))->toContain('Pen')->not->toContain('hunter2')
            ->and(($this->old)())->toBe(1);
    });
});

describe('a field that is closed', function (): void {
    it('does not open itself with the answer sent for it', function (): void {
        $rate = fn (string $name): TextInput => TextInput::make($name)->disabled(fn (?string $state): bool => $state === 'locked')->dehydrated();
        ($this->serve)(fn (): array => [Group::make([TextInput::make('note'), $rate('rate')])->statePath('meta'), Repeater::make('lines')->schema([TextInput::make('name'), $rate('rate')])]);
        $this->expense->update(['meta' => ['note' => 'Late', 'rate' => 'locked'], 'lines' => [['name' => 'Pen', 'rate' => 'locked']]]);

        expect(($this->save)(['meta' => ['rate' => 'unlocked']])->structured['errors'] ?? [])->toHaveKey('meta.rate')
            ->and($this->expense->refresh()->meta['rate'])->toBe('locked')
            ->and(($this->save)(['meta' => ['rate' => 'locked', 'note' => 'Paid']])->isError)->toBeFalse()
            ->and($this->expense->refresh()->meta)->toEqual(['note' => 'Paid', 'rate' => 'locked']);
    });

    it('is refused where the hook that closes it empties what was sent, though that is what it held', function (): void {
        ($this->serve)(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set, ?string $state) => blank($state) ? $set('answer', null) : null),
            TextInput::make('answer')->visible(fn (Get $get): bool => filled($get('title')))->dehydratedWhenHidden(),
        ]);
        $this->expense->update(['answer' => 'up']);

        expect(($this->save)(['title' => null, 'answer' => 'up'])->structured['errors'] ?? [])->toHaveKey('answer')
            ->and($this->expense->refresh()->answer)->toBe('up')
            ->and(($this->save)(['title' => 'Bus', 'answer' => 'up'])->isError)->toBeFalse()
            ->and($this->expense->refresh()->only('title', 'answer'))->toBe(['title' => 'Bus', 'answer' => 'up']);
    });

    it('is asked about again after the hooks of a list\'s item', function (): void {
        ($this->serve)(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('name')->afterStateUpdated(fn (Set $set) => $set('locked', true)),
            Toggle::make('locked'),
            TextInput::make('value')->disabled(fn (Get $get): bool => (bool) $get('locked'))->dehydrated(),
        ])]);

        expect(($this->save)(['lines' => [['name' => 'Pen', 'value' => 250]]])->structured['errors'] ?? [])->toHaveKey('lines.0.value')
            ->and($this->expense->refresh()->lines)->toBe([]);
    });

    it('is one the form only shows, as readOnly() says', function (): void {
        ($this->serve)(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set, ?string $state) => $set('answer', "For {$state}")),
            TextInput::make('answer')->readOnly(),
            TextInput::make('receipt')->readOnly(fn (?Expense $record): bool => $record?->title === 'Taxi'),
            Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('price')->readOnly()]),
        ]);
        $input = $this->mcpTool('filament_save_expense')->input;

        expect($input->get('answer')?->hidden)->toBeTrue()
            ->and($input->get('lines.*.price')?->hidden)->toBeTrue()
            ->and($input->get('receipt')?->hidden)->toBeFalse()
            ->and(implode(' ', $input->get('receipt')->unexpressible ?? []))->toContain('it can be disabled')
            ->and(implode(' ', $input->get('lines')->unexpressible ?? []))->toContain('[price]')
            ->and(($this->save)(['answer' => 'mine'])->structured['errors'] ?? [])->toHaveKey('answer')
            ->and(($this->save)(['receipt' => 'mine'])->structured['errors'] ?? [])->toHaveKey('receipt')
            ->and(($this->save)(['lines' => [['name' => 'Pen', 'price' => 3]]])->structured['errors'] ?? [])->toHaveKey('lines.0.price')
            // What the form works out in it is still saved.
            ->and(($this->save)(['title' => 'Bus'])->isError)->toBeFalse()
            ->and($this->expense->refresh()->answer)->toBe('For Bus');
    });
});

describe('a file nothing was sent for', function (): void {
    beforeEach(function (): void {
        Storage::fake('receipts');
        config()->set('mcp-bridge.sources.filament.files', true);
        $this->files = fn (): array => [
            TextInput::make('title'),
            FileUpload::make('lines')->disk('receipts')->multiple(),
            FileUpload::make('receipt')->disk('receipts')->dehydrateStateUsing(fn (): null => null),
            Group::make([TextInput::make('note'), FileUpload::make('photo')->disk('receipts'), FileUpload::make('scans')->disk('receipts')->multiple()])->statePath('meta'),
        ];
    });

    it('is not written, whatever the form would make of it', function (mixed $lines, array $meta): void {
        ($this->serve)($this->files);
        ExpenseResource::$actions = fn (): array => [EditAction::make()->schema($this->files)];
        config()->set('mcp-bridge.sources.filament.actions.'.ExpenseResource::class.'.edit:edit', ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']]);
        $this->refreshMcpTools();

        foreach (['filament_save_expense', 'filament_edit_expense'] as $tool) {
            $this->expense->update(['title' => 'Taxi', 'lines' => $lines, 'receipt' => 'r.pdf', 'meta' => $meta]);
            $result = $this->callMcpTool($tool, ['id' => $this->expense->id, 'title' => $tool, 'meta' => ['note' => 'Paid']], $this->agent);

            expect($result->isError)->toBeFalse($result->text)
                ->and($this->expense->refresh())
                ->title->toBe($tool)
                ->lines->toBe($lines)
                ->receipt->toBe('r.pdf')
                ->meta->toBe([...$meta, 'note' => 'Paid']);
        }
    })->with([
        'none, and no word of it' => [null, ['note' => 'Late']],
        'none, written down' => [null, ['note' => 'Late', 'photo' => null, 'scans' => null]],
        'files under keys of their own' => [['front' => 'a.pdf', 'back' => 'b.pdf'], ['note' => 'Late', 'photo' => 'p.pdf', 'scans' => ['x' => 's.pdf']]],
    ]);

    it('is refused as text where several are taken, and nothing else is saved', function (): void {
        ($this->serve)($this->files);

        expect(($this->save)(['title' => 'Bus', 'lines' => 'not-an-id'])->structured['errors'] ?? [])->toHaveKey('lines')
            ->and($this->expense->refresh()->title)->toBe('Taxi');
    });
});
