<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\MarkdownEditor;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Panel;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Arr;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Expense;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource\EditExpense;
use Livewire\Livewire;

/*
 * What an agent is told of a form: what it holds for each field a call can
 * change, as the tool takes it back.
 */

beforeEach(function (): void {
    serveExpensesPanel();

    $this->serve = function (Closure $form, array $settings = ['read_form' => true]): void {
        $settle = fn (string $name, Closure $schema): Action => Action::make($name)
            ->schema($schema)
            ->fillForm(fn (Expense $record): array => $record->attributesToArray())
            ->action(fn (array $data, Expense $record) => $record->update($data));
        ExpenseResource::$form = $form;
        ExpenseResource::$actions = fn (): array => [
            $settle('settle', fn (): array => $form()),
            $settle('adjust', fn (?Expense $record): array => $form()),
            Action::make('close')->action(fn () => null),
        ];
        $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses'], ...$settings];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => array_fill_keys(['create:create', 'edit:save', 'edit:settle', 'edit:adjust', 'edit:close'], $authority)]);
        $this->refreshMcpTools();
    };
    $this->expense = Expense::query()->create(['title' => 'Taxi', 'meta' => ['note' => 'Late'], 'lines' => []]);
    $this->agent = expenseAgent();
    $this->call = fn (string $tool, array $sent, ?string $idempotencyKey = null): ToolResult => $this->callMcpTool("filament_{$tool}_expense", $tool === 'create' ? $sent : ['id' => $this->expense->id, ...$sent], $this->agent, idempotencyKey: $idempotencyKey);
    $this->read = fn (string $tool = 'save'): array => ($this->call)($tool, ['read_form' => true])->structured['data'] ?? [];
});

afterEach(function (): void {
    if (class_exists(Panel::class)) {
        ExpenseResource::$form = ExpenseResource::$fill = ExpenseResource::$infolist = ExpenseResource::$actions = ExpenseResource::$recordActions = null;
    }
});

/** A field of each kind that holds its value in its own way. */
function formOfKinds(): Closure
{
    return fn (): array => [
        TextInput::make('title'),
        RichEditor::make('answer'),
        Section::make('Terms')->statePath('meta')->schema([
            Toggle::make('paid'),
            Select::make('kind')->options(['a' => 'A', '5' => 'Five']),
            Select::make('kinds')->multiple()->options(['a' => 'A', '5' => 'Five']),
            CheckboxList::make('boxes')->options(['a' => 'A', 'b' => 'B']),
            TagsInput::make('tags'),
            DateTimePicker::make('at')->timezone('Africa/Cairo'),
            DatePicker::make('day'),
            TimePicker::make('time'),
            TextInput::make('count')->numeric(),
            TextInput::make('number'),
            TextInput::make('limit')->numeric()
                ->formatStateUsing(fn (?int $state): ?float => $state === null ? null : $state / 100)
                ->dehydrateStateUsing(fn (int|float|string|null $state): ?int => $state === null ? null : (int) round($state * 100)),
            TextInput::make('unset'),
            KeyValue::make('pairs'),
            MarkdownEditor::make('mark'),
        ]),
        Repeater::make('lines')->schema([
            Hidden::make('key'),
            TextInput::make('name'),
            // Stored as yes or no, and shown as the word.
            TextInput::make('value')
                ->formatStateUsing(fn (mixed $state): mixed => is_bool($state) ? ($state ? 'true' : 'false') : $state)
                ->dehydrateStateUsing(fn (mixed $state): mixed => ['true' => true, 'false' => false][$state] ?? $state),
            RichEditor::make('text'),
            TextInput::make('total')->disabled()->dehydrated(),
            Repeater::make('tags')->simple(TextInput::make('tag')),
            Repeater::make('of')->schema([Hidden::make('key'), TextInput::make('label')]),
            Builder::make('blocks')->blocks([Block::make('fare')->schema([Hidden::make('key'), TextInput::make('km')]), Block::make('note')->schema([TextInput::make('text')])]),
        ]),
    ];
}

function kindsOfExpense(): array
{
    return [
        'title' => 'Taxi',
        'answer' => '<p>To <strong>Giza</strong></p>',
        'meta' => [
            'paid' => true, 'kind' => '5', 'kinds' => ['a', '5'], 'boxes' => ['a'], 'tags' => ['x', 'y'], 'at' => '2027-01-04 07:00:00', 'day' => '2027-01-04',
            'time' => '09:30:00', 'count' => 7, 'number' => 7, 'limit' => 1250, 'unset' => null, 'pairs' => ['a' => '1', 'b' => '2'], 'mark' => "# Ride\n",
        ],
        'lines' => [
            ['key' => 'k1', 'name' => 'Ride', 'value' => false, 'text' => '<p>Blue</p>', 'total' => '5', 'tags' => ['x', 'y'], 'of' => [['key' => 'o1', 'label' => 'Up'], ['key' => 'o2', 'label' => 'Down']], 'blocks' => [['type' => 'fare', 'data' => ['key' => 'b1', 'km' => '3']], ['type' => 'note', 'data' => ['text' => 'Late']]]],
            ['key' => 'k2', 'name' => 'Toll', 'value' => '9', 'text' => '<p>Red</p>', 'total' => null, 'tags' => [], 'of' => [], 'blocks' => []],
        ],
    ];
}

describe('reading a form', function (): void {
    it('is offered only where it is switched on, and by a tool that has a form', function (): void {
        $has = fn (string $tool): bool => $this->mcpTool("filament_{$tool}_expense")?->input->get('read_form') !== null;
        $form = fn (): array => [TextInput::make('title')];

        ($this->serve)($form, []);
        expect($has('save'))->toBeFalse()
            ->and(($this->call)('save', ['read_form' => true])->errorCode)->toBe('MCP_BRIDGE_UNKNOWN_ARGUMENT');

        ($this->serve)($form);
        expect([$has('save'), $has('settle'), $has('adjust'), $has('create'), $has('close')])->toBe([true, true, true, true, false]);

        config()->set('mcp-bridge.sources.filament.read_forms', true);
        ($this->serve)($form, []);
        expect($has('save'))->toBeTrue();
        ($this->serve)($form, ['read_form' => false]);
        expect($has('save'))->toBeFalse();

        config()->set('mcp-bridge.sources.filament.read_forms', false);
        config()->set('mcp-bridge.sources.filament.panel', ['desk' => ['read_forms' => true]]);
        ($this->serve)($form, []);
        expect($has('save'))->toBeTrue();

        // A field of that name is the form's, which was served before this was.
        ($this->serve)(fn (): array => [TextInput::make('title'), TextInput::make('read_form')]);
        expect($this->mcpTool('filament_save_expense')?->input->get('read_form')?->origin)->toBe(['filament:form']);
    });

    it('is answered with what the form holds, as the tool takes it', function (): void {
        ($this->serve)(formOfKinds());
        $this->expense->update(kindsOfExpense());
        $form = ($this->read)()['form'];

        expect($form['answer'])->toBe('<p>To <strong>Giza</strong></p>')
            ->and(Arr::only($form['meta'], ['at', 'limit', 'unset', 'pairs', 'kinds']))->toEqual(['at' => '2027-01-04 09:00:00', 'limit' => 12.5, 'unset' => null, 'pairs' => ['a' => '1', 'b' => '2'], 'kinds' => ['a', '5']])
            ->and(Arr::except($form['lines'][0], ['text']))->toBe([
                'key' => 'k1', 'name' => 'Ride', 'value' => 'false', 'total' => '5', 'tags' => ['x', 'y'], 'of' => [['key' => 'o1', 'label' => 'Up'], ['key' => 'o2', 'label' => 'Down']],
                'blocks' => [['type' => 'fare', 'data' => ['key' => 'b1', 'km' => '3']], ['type' => 'note', 'data' => ['text' => 'Late']]],
            ])
            ->and(($this->read)()['time_zones'])->toBe(['meta.at' => 'Africa/Cairo', 'meta.time' => 'UTC'])
            ->and(($this->read)('adjust')['form'])->toEqual(['data' => $form]);
    });

    it('is taken back as it was read, and one item is changed by it', function (string $tool): void {
        ($this->serve)(formOfKinds());
        $saved = function (array $sent) use ($tool): array {
            $this->expense->update(kindsOfExpense());
            $result = ($this->call)($tool, $sent);

            return $result->isError ? [$result->text] : Arr::only($this->expense->refresh()->attributesToArray(), ['title', 'answer', 'meta', 'lines']);
        };
        // What the form itself makes of a record nobody changed.
        $untouched = $saved([]);
        $this->expense->update(kindsOfExpense());
        $form = ($this->read)($tool)['form'];

        expect($saved($form))->toEqual($untouched);

        $at = $tool === 'adjust' ? 'data.' : '';
        data_set($form, "{$at}lines.0.name", 'Long ride');
        data_set($form, "{$at}lines.0.of.1.label", 'Up again');
        $expected = $untouched;
        data_set($expected, 'lines.0.name', 'Long ride');
        data_set($expected, 'lines.0.of.1.label', 'Up again');

        expect($saved($form))->toEqual($expected);
    })->with(['the edit page\'s' => 'save', 'an action\'s' => 'settle', 'one built for the record' => 'adjust']);

    it('is taken back where a field saves as a document', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), RichEditor::make('meta.text')->json()]);
        // As the form saves it, so that what is read can only change it.
        ($this->call)('save', ['meta' => ['text' => '<p>To <strong>Giza</strong></p>']]);
        $saved = $this->expense->refresh()->meta;
        $form = ($this->read)()['form'];

        expect($form)->toBe(['title' => 'Taxi', 'meta' => ['text' => '<p>To <strong>Giza</strong></p>']])
            ->and(($this->call)('save', $form)->isError)->toBeFalse()
            ->and($this->expense->refresh()->meta)->toBe($saved);
    });

    it('is taken back where a field saves through a relationship', function (): void {
        // Filament asks for distinct rows, and PostgreSQL compares no json.
        Schema::dropColumns('expenses', ['lines', 'meta']);
        ($this->serve)(fn (): array => [
            TextInput::make('title'),
            Select::make('related')->multiple()->relationship('related', 'title'),
            Section::make()->relationship('parent')->schema([TextInput::make('title')]),
        ]);
        $this->expense->parent()->associate(Expense::query()->create(['title' => 'Trip']))->save();
        $this->expense->related()->attach($bus = Expense::query()->create(['title' => 'Bus']));
        $form = ($this->read)()['form'];

        expect($form)->toBe(['title' => 'Taxi', 'related' => [(string) $bus->getKey()], 'parent' => ['title' => 'Trip']])
            ->and(($this->call)('save', $form)->isError)->toBeFalse()
            ->and($this->expense->related()->pluck('title')->all())->toBe(['Bus'])
            ->and($this->expense->refresh()->parent?->title)->toBe('Trip');
    });

    it('runs no hook once it is sent back, since nothing changed', function (Closure $field, array $held): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), $field()->afterStateUpdated(fn (Set $set) => $set('title', 'Lost'))]);
        $this->expense->update($held);
        $form = ($this->read)()['form'];

        expect(($this->call)('save', $form)->isError)->toBeFalse()
            ->and($this->expense->refresh()->only(['title', ...array_keys($held)]))->toEqual(['title' => 'Taxi', ...$held]);
    })->with([
        'a rich text' => [fn (): RichEditor => RichEditor::make('answer'), ['answer' => '<p>To <strong>Giza</strong></p>']],
        'a list with a value the form hides' => [fn (): Repeater => Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('cost')->hidden()->dehydratedWhenHidden()]), ['lines' => [['name' => 'Pen', 'cost' => '5']]]],
        'a list with one it has no field for' => [fn (): Repeater => Repeater::make('lines')->schema([TextInput::make('name')]), ['lines' => [['name' => 'Pen', 'cost' => '5']]]],
        'a list with a rich text in it' => [fn (): Repeater => Repeater::make('lines')->schema([TextInput::make('name'), RichEditor::make('text'), RichEditor::make('note')->disabled()->dehydrated()]), ['lines' => [['name' => 'Pen', 'text' => '<p>Blue</p>', 'note' => '<p>Kept</p>', 'bare' => 'Kept']]]],
    ]);

    it('runs the hook of a list that is sent as it was read once another answer emptied it', function (): void {
        ($this->serve)(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('lines', [])),
            Repeater::make('lines')->schema([TextInput::make('name')])->afterStateUpdated(fn (Set $set, array $state) => $set('answer', count($state).' left')),
            TextInput::make('answer'),
        ]);
        $this->expense->update(['lines' => $lines = [['name' => 'Pen', 'cost' => '5']]]);

        expect(($this->call)('save', ['title' => 'Bus', 'lines' => [['name' => 'Pen']]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->only(['lines', 'answer']))->toEqual(['lines' => $lines, 'answer' => '1 left']);
    });

    it('runs nothing, asks for no confirmation and never answers from an idempotency key', function (): void {
        $ran = [];
        ($this->serve)(function () use (&$ran): array {
            return [TextInput::make('title')->live()->afterStateUpdated(function () use (&$ran): void {
                $ran[] = 'hook';
            })];
        }, ['read_form' => true, 'confirm' => true]);
        $first = ($this->call)('save', ['read_form' => true], 'k1');
        $this->expense->update(['title' => 'Bus']);
        $again = ($this->call)('save', ['read_form' => true], 'k1');

        expect($first->structured['data'])->toBe(['form' => ['title' => 'Taxi']])
            ->and($again->structured['data'])->toBe(['form' => ['title' => 'Bus']])
            ->and($ran)->toBe([])
            ->and($this->expense->refresh()->title)->toBe('Bus')
            // Saying no to it is running the tool.
            ->and(($this->call)('save', ['title' => 'Tram', 'read_form' => false])->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED');

        app(DeferredCallbackCollection::class)->invoke();
        expect(McpAuditEntry::query()->firstOrFail()->arguments)->toMatchArray(['read_form' => true]);
    });

    it('takes no answers beside it, and any value but a no asks for it', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title')]);

        expect(array_keys(($this->call)('save', ['title' => 'Bus', 'read_form' => true])->structured['errors'] ?? []))->toBe(['read_form'])
            ->and(array_keys(($this->call)('adjust', ['data' => ['title' => 'Bus'], 'read_form' => true])->structured['errors'] ?? []))->toBe(['read_form'])
            ->and(($this->call)('save', ['read_form' => 'yes'])->structured['data'])->toBe(['form' => ['title' => 'Taxi']])
            ->and($this->expense->refresh()->title)->toBe('Taxi');
    });

    it('asks the scope and the action\'s own checks, and finds the record, as any call does', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title')]);
        $reader = $this->agent->withMcpToken($this->agent->createMcpToken('reader', ['expenses:read'])->accessToken);
        $ask = fn (int $id, object $as): ToolResult => $this->callMcpTool('filament_save_expense', ['id' => $id, 'read_form' => true], $as);

        expect($ask($this->expense->id, $reader)->errorCode)->toBe('MCP_BRIDGE_SCOPE')
            ->and($ask(999, expenseAgent())->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND');

        foreach (['hidden', 'disabled'] as $shut) {
            ExpenseResource::$actions = fn (): array => [Action::make('settle')->{$shut}(fn (Expense $record): bool => $record->title === 'Taxi')->fillForm(['title' => 'Kept'])->schema([TextInput::make('title')])];
            $result = $this->callMcpTool('filament_settle_expense', ['id' => $this->expense->id, 'read_form' => true], expenseAgent());

            expect($result->isError)->toBeTrue()->and($result->text)->toContain('not available')->not->toContain('Kept');
        }
    });
});

describe('a form that is read', function (): void {
    it('tells no secret, nothing withheld and nothing the form does not let this person fill', function (string $tool): void {
        config()->set('mcp-bridge.security.withhold', ['meta.internal', 'data.meta.cost', $tool === 'adjust' ? 'form.data.meta.path' : 'form.meta.path']);
        config()->set('mcp-bridge.sources.filament.resources', [ExpenseResource::class => ['withhold' => ['meta.margin'], 'withhold_input' => ['meta.status']]]);
        ($this->serve)(fn (): array => [
            TextInput::make('title'), Hidden::make('receipt'),
            Section::make()->statePath('meta')->schema([
                TextInput::make('note'), TextInput::make('code')->password(), TextInput::make('api_token'), TextInput::make('internal'), TextInput::make('cost'),
                TextInput::make('margin'), TextInput::make('status'), FileUpload::make('scan'),
                TextInput::make('mine')->hidden(fn (): bool => true), TextInput::make('shut')->disabled(fn (): bool => true), KeyValue::make('pairs'),
                TextInput::make('script')->hiddenJs('true'), Section::make()->visibleJs('false')->schema([TextInput::make('inner')]), TextInput::make('path'),
            ]),
        ], ['read_form' => true, 'accept_secrets' => ['meta.code', 'meta.api_token', 'meta.internal', 'meta.cost'], 'withhold_input' => ['meta.scan']]);
        $names = ['code', 'api_token', 'internal', 'cost', 'margin', 'status', 'scan', 'mine', 'shut', 'script', 'inner', 'path'];
        $this->expense->update(['receipt' => 'worth-receipt', 'meta' => ['note' => 'Late', 'pairs' => ['a' => '1', 'api_token' => 'worth-pairs'], ...array_combine($names, array_map(fn (string $name): string => "worth-{$name}", $names))]]);
        $result = ($this->call)($tool, ['read_form' => true]);
        $form = $tool === 'adjust' ? $result->structured['data']['form']['data'] : $result->structured['data']['form'];

        expect($form)->toBe(['title' => 'Taxi', 'meta' => ['note' => 'Late']])
            ->and($result->text)->not->toContain('worth-')
            // Each names its field, whose own name can be a secret's.
            ->and(array_map(fn (string $why): string => Str::between($why, '[meta.', ']'), $result->structured['data']['left_out']))->toBe(['code', 'api_token', 'internal', 'cost', 'margin', 'status', 'scan', 'pairs', 'script', 'inner', 'path']);
    })->with(['the edit page\'s' => 'save', 'one built for the record' => 'adjust']);

    it('leaves a list of blocks out with a field that is withheld as an answer names it', function (string $name): void {
        config()->set('mcp-bridge.security.withhold', [$name]);
        ($this->serve)(fn (): array => [TextInput::make('title'), Builder::make('lines')->blocks([Block::make('fare')->schema([TextInput::make('margin'), TextInput::make('km')])])]);
        $this->expense->update(['lines' => [['type' => 'fare', 'data' => ['margin' => 'worth-it', 'km' => '5']]]]);
        $result = ($this->call)('save', ['read_form' => true]);

        expect($result->text)->not->toContain('worth-it')
            ->and($result->structured['data']['form'])->toBe(['title' => 'Taxi'])
            ->and($result->structured['data']['left_out'])->toHaveCount(1);
    })->with(['data.lines.data.margin', 'data.lines.*.data.margin', 'form.lines.data.margin']);

    it('leaves a list out whose items hold what no tool shows, and a key of theirs that is withheld', function (Closure $field, bool $isTold): void {
        config()->set('mcp-bridge.sources.filament.resources', [ExpenseResource::class => ['withhold' => ['lines.margin']]]);
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->schema([TextInput::make('name'), $field()])], ['read_form' => true, 'accept_secrets' => ['lines.pin'], 'withhold_input' => []]);
        $this->expense->update(['lines' => [['name' => 'Pen', 'pin' => 'worth-it', 'margin' => 'worth-it', 'pairs' => ['api_token' => 'worth-it'], 'bare' => 'worth-it']]]);
        $result = ($this->call)('save', ['read_form' => true]);

        expect($result->text)->not->toContain('worth-it')
            ->and($result->structured['data']['form'])->toBe(['title' => 'Taxi', ...($isTold ? ['lines' => [['name' => 'Pen']]] : [])])
            ->and($result->structured['data']['left_out'] ?? [])->toHaveCount($isTold ? 0 : 1)
            ->and($result->structured['data']['left_out'][0] ?? '[lines]')->toStartWith('[lines]');
    })->with([
        'a secret' => [fn (): TextInput => TextInput::make('pin')->password(), false],
        'one withheld' => [fn (): TextInput => TextInput::make('margin'), false],
        'one the browser shows or hides' => [fn (): TextInput => TextInput::make('bare')->visibleJs('true'), false],
        'keys and values with a secret' => [fn (): KeyValue => KeyValue::make('pairs'), false],
        'a hidden one withheld' => [fn (): Hidden => Hidden::make('margin'), true],
        'one the form has no field for' => [fn (): TextInput => TextInput::make('name'), true],
        'one closed for this person' => [fn (): TextInput => TextInput::make('bare')->hidden(fn (): bool => true), true],
    ]);

    it('is never cut, since what was cut would be gone once it is sent back', function (): void {
        config()->set('mcp-bridge.output.max_items', 3);
        config()->set('mcp-bridge.output.max_string', 20);
        ($this->serve)(fn (): array => [TextInput::make('title'), TextInput::make('answer'), TagsInput::make('meta.tags'), Repeater::make('lines')->schema([TextInput::make('name'), TextInput::make('note')->default('None')])]);
        $this->expense->update([
            'title' => str_repeat('Taxi ', 20), 'answer' => null, 'meta' => ['tags' => range(1, 9)],
            'lines' => $lines = array_map(fn (int $at): array => ['name' => "Line {$at}", 'note' => null], range(1, 9)),
        ]);

        expect(($this->read)())->toEqual(['form' => ['title' => str_repeat('Taxi ', 20), 'answer' => null, 'meta' => ['tags' => range(1, 9)], 'lines' => $lines]]);

        // What is too long for an answer is left out whole, the longest first.
        config()->set('mcp-bridge.output.token_budget', 60);
        $read = ($this->read)();
        expect(array_keys($read['form']))->toBe(['title', 'answer', 'meta'])
            ->and($read['left_out'][0])->toStartWith('[lines] is too long');
    });

    it('holds what a new record starts with', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title')->default('Taxi'), Repeater::make('lines')->schema([TextInput::make('name')->default('Pen')])->defaultItems(2)]);

        expect(($this->read)('create'))->toBe(['form' => ['title' => 'Taxi', 'lines' => [['name' => 'Pen'], ['name' => 'Pen']]]]);
    });

    it('has a list of single values left out where one of them cannot be told, or Filament itself opens it wrong', function (Closure $field, mixed $value): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->simple($field())]);
        $this->expense->update(['lines' => [$value]]);
        $read = ($this->read)();

        expect($read['form'])->toBe(['title' => 'Taxi'])->and($read['left_out'][0])->toStartWith('[lines]');
    })->with([
        'texts one of which is closed' => [fn (): TextInput => TextInput::make('tag')->disabled(fn (mixed $state): bool => $state === 'shut'), 'shut'],
        'switches' => [fn (): Toggle => Toggle::make('on'), true],
        'keys and values' => [fn (): KeyValue => KeyValue::make('pairs'), ['a' => '1']],
        'rich texts' => [fn (): RichEditor => RichEditor::make('text'), '<p>Blue</p>'],
    ]);

    it('tells no one whose a new record is to be, and takes the signed-in person for it', function (): void {
        config()->set('mcp-bridge.security.fill_from_auth', ['lines.*.owner']);
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('lines')->schema([TextInput::make('name')->default('Pen'), Hidden::make('owner')->default('worth-it')])]);
        $form = ($this->read)('create')['form'];
        $result = ($this->call)('create', [...$form, 'title' => 'Bus']);

        expect($form)->toBe(['title' => null, 'lines' => [['name' => 'Pen']]])
            ->and($result->isError)->toBeFalse($result->text)
            ->and(Expense::query()->where('title', 'Bus')->sole()->lines)->toEqual([['name' => 'Pen', 'owner' => $this->agent->getKey()]]);
    });

    it('has the rows of a relationship left out, which no call changes', function (): void {
        ($this->serve)(fn (): array => [TextInput::make('title'), Repeater::make('parts')->relationship()->schema([TextInput::make('title')])]);
        $this->expense->parts()->create(['title' => 'Wheel']);
        $read = ($this->read)();

        expect($read['form'])->toBe(['title' => 'Taxi'])->and($read['left_out'][0])->toStartWith('[parts] lists saved records');
    });
});

it('holds for each field what the edit page holds for a person', function (): void {
    ($this->serve)(formOfKinds());
    $this->expense->update(kindsOfExpense());
    Filament::setCurrentPanel('desk');
    Filament::getCurrentPanel()->breadcrumbs(false);
    $this->actingAs($this->agent, 'web');
    $page = Livewire::test(EditExpense::class, ['record' => $this->expense->id])->get('data');
    $form = ($this->read)()['form'];

    expect(Arr::except($form['meta'], ['pairs']))->toEqual(Arr::except($page['meta'], ['pairs']))
        ->and(array_column($form['lines'], 'value'))->toBe(array_column($page['lines'], 'value'));
});
