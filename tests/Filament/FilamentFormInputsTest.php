<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\FusedGroup;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rules\Unique;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Models\McpUpload;
use KayedSpace\McpBridge\Schema\JsonSchemaCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Expense;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;
use KayedSpace\McpBridge\Uploads\UploadStore;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;

/*
 * What a form asks an agent for, one form per test: the limits it publishes
 * and the files it keeps to itself.
 */

/**
 * Serves the create and edit forms with these fields.
 *
 * @param  Closure(): array<Component>  $form
 * @param  array<string, mixed>  $settings  of both entries
 */
function serveExpenseForm(Closure $form, array $settings = []): void
{
    $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses'], ...$settings];
    ExpenseResource::$form = $form;

    config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['create:create' => $authority, 'edit:save' => $authority]]);
}

/** What a client reads of a field: its description, with the limits only words can carry. */
function described(Field $field): string
{
    return (string) (new ReflectionMethod(JsonSchemaCompiler::class, 'description'))->invoke(app(JsonSchemaCompiler::class), $field);
}

beforeEach(function (): void {
    serveExpensesPanel();
});

afterEach(function (): void {
    if (! class_exists(Panel::class)) {
        return;
    }

    ExpenseResource::$form = ExpenseResource::$actions = ExpenseResource::$recordActions = null;
});

describe('the limits a form publishes', function (): void {
    /**
     * Each setting as a field written with it, the value written down, and
     * what the schema, or its words, say of that value.
     */
    dataset('limits', [
        'maxLength' => [fn (mixed $limit) => TextInput::make('answer')->maxLength($limit), 10, ['max' => 10]],
        'minLength' => [fn (mixed $limit) => TextInput::make('answer')->minLength($limit), 3, ['min' => 3]],
        'length' => [fn (mixed $limit) => TextInput::make('answer')->length($limit), 4, ['min' => 4, 'max' => 4]],
        'maxValue' => [fn (mixed $limit) => TextInput::make('answer')->numeric()->maxValue($limit), 100, ['max' => 100.0]],
        'minValue' => [fn (mixed $limit) => TextInput::make('answer')->numeric()->minValue($limit), 5, ['min' => 5.0]],
        'required' => [fn (mixed $limit) => TextInput::make('answer')->required($limit), true, ['required' => true]],
        'regex' => [fn (mixed $limit) => TextInput::make('answer')->regex($limit), '/^a/', ['pattern' => '^a']],
        'in' => [fn (mixed $limit) => TextInput::make('answer')->in($limit), ['a', 'b'], ['enum' => ['a', 'b']]],
        'maxItems' => [fn (mixed $limit) => Repeater::make('answer')->schema([TextInput::make('n')])->maxItems($limit), 2, ['max' => 2]],
        'minItems' => [fn (mixed $limit) => Repeater::make('answer')->schema([TextInput::make('n')])->minItems($limit), 1, ['min' => 1]],
        'maxDate' => [fn (mixed $limit) => DatePicker::make('answer')->maxDate($limit), '2027-01-31', ['words' => 'it must be on or before 2027-01-31']],
        'minDate' => [fn (mixed $limit) => DatePicker::make('answer')->minDate($limit), '2027-01-01', ['words' => 'it must be on or after 2027-01-01']],
        'after' => [fn (mixed $limit) => DatePicker::make('answer')->after($limit), '2027-01-01', ['words' => 'it must be after 2027-01-01']],
        'a rule' => [fn (mixed $limit) => TextInput::make('answer')->rules([$limit]), 'max:4', ['max' => 4]],
        'a rule\'s condition' => [fn (mixed $limit) => TextInput::make('answer')->rule('max:7', $limit), true, ['max' => 7]],
        'a slider\'s maximum' => [fn (mixed $limit) => Slider::make('answer')->maxValue($limit), 50, ['min' => 0.0, 'max' => 50.0]],
        'a radio\'s options' => [fn (mixed $limit) => Radio::make('answer')->options($limit), ['a' => 'A'], ['enum' => ['a']]],
        'toggle buttons\' options' => [fn (mixed $limit) => ToggleButtons::make('answer')->options($limit), ['a' => 'A'], ['enum' => ['a']]],
    ]);

    it('publishes a limit written down', function (Closure $field, mixed $written, array $published): void {
        serveExpenseForm(fn (): array => [$field($written)]);

        $answer = $this->mcpTool('filament_create_expense')->input->get('answer');

        isset($published['words'])
            ? expect(described($answer))->toContain($published['words'])
            : expect($answer?->toArray())->toMatchArray($published);
    })->with('limits');

    it('leaves out one a closure works out, unasked, and says it depends on the record', function (Closure $field, mixed $written, array $published): void {
        // Asked with nobody signed in and no record it would answer for a
        // record that does not exist, or fail and cost the form.
        serveExpenseForm(fn (): array => [$field(fn (?Expense $record): mixed => throw new RuntimeException('Asked without a record.'))]);

        $answer = $this->mcpTool('filament_create_expense')->input->get('answer');

        expect($answer?->min)->toBeNull()
            ->and($answer?->max)->toBeNull()
            ->and($answer?->pattern)->toBeNull()
            ->and($answer?->enum)->toBe([])
            ->and($answer?->required)->toBe(isset($published['max']) && $published['max'] === 50.0)
            ->and(described($answer))->toMatch(match (true) {
                isset($published['required']) => '/it can be required, depending on the record or the other answers/',
                // Which choices it offers is asked for as options_for.
                isset($published['enum']) && $published['enum'] === ['a'] => '/options_for/',
                $written === 'max:4', $published === ['max' => 7], $published === ['words' => 'it must be after 2027-01-01'] => '/further checks run when it is sent/',
                default => '/its limits depend on the record or the other answers/',
            });
    })->with('limits');

    it('still accepts an answer the real record allows', function (): void {
        serveExpenseForm(fn (): array => [TextInput::make('answer')->numeric()->maxValue(fn (?Expense $record): int => $record?->exists ? 1000 : 5)]);
        $expense = Expense::query()->create();
        $agent = expenseAgent();

        expect($this->callMcpTool('filament_save_expense', ['id' => $expense->id, 'answer' => 100], $agent)->isError)->toBeFalse()
            ->and($this->callMcpTool('filament_save_expense', ['id' => $expense->id, 'answer' => 1001], $agent)->structured['errors']['answer'] ?? [])->not->toBe([])
            ->and($expense->refresh()->answer)->toBe('100');
    });

    it('keeps one that asks only which page it is on, which every record shares', function (): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('answer')->required(fn (string $operation): bool => $operation === 'create')->maxLength(fn (string $operation): int => $operation === 'create' ? 10 : 20),
        ]);

        expect($this->mcpTool('filament_create_expense')->input->get('answer'))->required->toBeTrue()->max->toBe(10)
            ->and($this->mcpTool('filament_save_expense')->input->get('answer'))->max->toBe(20);
    });

    it('never publishes the day the manifest was built', function (): void {
        // Not in the month of the example its description writes a date as.
        $this->travelTo('2031-05-06');
        serveExpenseForm(fn (): array => [DatePicker::make('answer')->minDate(now())]);

        expect(described($this->mcpTool('filament_create_expense')->input->get('answer')))
            ->toContain('further checks run when it is sent')->not->toContain(now()->format('Y-m'));
    });

    it('still says what a unique rule asks when a closure narrows it', function (): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('answer')->unique('expenses', 'answer', modifyRuleUsing: fn (Unique $rule, ?Expense $record): Unique => $rule->where('title', $record?->title)),
            // One that needs the record says less, and costs nothing else.
            TextInput::make('title')->unique('expenses', 'title', modifyRuleUsing: fn (Unique $rule): Unique => throw new RuntimeException('Asked without a record.')),
        ]);
        $input = $this->mcpTool('filament_create_expense')->input;

        expect(described($input->get('answer')))->toContain('it must not be taken already')
            ->and(described($input->get('title')))->toContain('further checks run when it is sent');
    });

    it('refuses a create whose withheld field may be required, which nobody could fill', function (Closure $required, bool $served): void {
        serveExpenseForm(fn (): array => [TextInput::make('title'), TextInput::make('answer')->required($required)], ['withhold_input' => ['answer']]);

        $served
            ? expect($this->mcpTool('filament_create_expense')->input->get('answer')?->hidden)->toBeTrue()
            : $this->assertToolRefused('filament:'.ExpenseResource::class.':create:create', 'MCP_BRIDGE_SOURCE_REFUSED');
    })->with([
        'required of a blank record' => [fn (?Expense $record): bool => $record === null, false],
        'not required of a blank record' => [fn (?Expense $record): bool => $record !== null, true],
        'fails without a record' => [fn (): bool => throw new RuntimeException('Asked without a record.'), false],
    ]);
});

describe('words that ask for the record', function (): void {
    /** Serves one form three ways: as a row action's, as an edit page action's and as the edit page's own. */
    function serveExpenseWords(Closure $form): void
    {
        $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']];
        $pay = fn (): Action => Action::make('pay')->schema($form())->action(fn () => null);
        ExpenseResource::$form = $form;
        ExpenseResource::$actions = fn (): array => [$pay()->name('refund')];
        ExpenseResource::$recordActions = fn (): array => [$pay()];

        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['table:pay' => $authority, 'edit:refund' => $authority, 'edit:save' => $authority]]);
    }

    dataset('words', [
        'a help text' => [fn (Closure $words): array => [TextInput::make('answer')->helperText($words)]],
        'a help text around two fields' => [fn (Closure $words): array => [FusedGroup::make([TextInput::make('answer'), TextInput::make('title')])->helperText($words)]],
        'a hint' => [fn (Closure $words): array => [TextInput::make('answer')->hint($words)]],
        'a hint\'s icon' => [fn (Closure $words): array => [TextInput::make('answer')->hintIcon($words)]],
        'a label' => [fn (Closure $words): array => [TextInput::make('answer')->label($words)]],
        'a section\'s heading' => [fn (Closure $words): array => [Section::make($words)->schema([TextInput::make('answer')])]],
        'a tab\'s label' => [fn (Closure $words): array => [Tabs::make()->tabs([Tab::make($words)->schema([TextInput::make('answer')])])]],
    ]);

    it('cost an action of a record nothing, and are never said of a blank one', function (Closure $form): void {
        foreach ([
            'asked for' => fn (Expense $record): string => 'Remaining '.strlen((string) $record->title),
            'failing without one' => fn (): string => throw new RuntimeException('Asked without a record.'),
        ] as $words) {
            serveExpenseWords(fn (): array => $form($words));
            $this->refreshMcpTools();

            foreach (['filament_pay_expense', 'filament_refund_expense', 'filament_save_expense'] as $tool) {
                expect($this->mcpTool($tool)->input->get('answer'))->not->toBeNull()
                    ->and((string) $this->mcpTool($tool)->input->get('answer')?->description)->not->toContain('Remaining');
            }
        }
    })->with('words');

    it('are said when the closure asks for no record', function (): void {
        serveExpenseWords(fn (): array => [
            TextInput::make('answer')->label(fn (): string => 'Amount')->helperText(fn (string $operation): string => 'In pounds.'),
        ]);

        foreach (['filament_pay_expense', 'filament_refund_expense', 'filament_save_expense'] as $tool) {
            expect($this->mcpTool($tool)->input->get('answer')?->description)->toBe('Amount. In pounds.');
        }
    });

    it('still refuse a form that has no record in the panel either', function (): void {
        serveExpenseForm(fn (): array => [TextInput::make('answer')->helperText(fn (Expense $record): string => "Remaining {$record->title}")]);
        $this->assertToolRefused('filament:'.ExpenseResource::class.':create:create', 'MCP_BRIDGE_SOURCE_REFUSED');

    });

    it('keep a field that a closure puts beside a heading', function (): void {
        serveExpenseWords(fn (): array => [Section::make('Payment')->afterHeader(fn (Expense $record): array => [TextInput::make('more')])->schema([TextInput::make('answer')])]);

        foreach (['filament_pay_expense', 'filament_refund_expense', 'filament_save_expense'] as $tool) {
            expect($this->mcpTool($tool)->input->fields)->toHaveKeys(['answer', 'more']);
        }
    });

    it('hide neither a secret nor a file beside them', function (Closure $field, string $message): void {
        serveExpenseWords(fn (): array => [TextInput::make('answer')->helperText(fn (Expense $record): string => "Remaining {$record->title}"), $field()]);

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.ExpenseResource::class.':table:pay'][0]->message)->toContain($message);
    })->with([
        'a secret' => [fn (): TextInput => TextInput::make('pin')->password(), 'its form asks for a secret'],
        'a file' => [fn (): FileUpload => FileUpload::make('receipt'), 'its form asks for a file in [receipt]'],
    ]);

    it('leave the action\'s own words out of the tool\'s description', function (): void {
        ExpenseResource::$actions = fn (): array => [
            Action::make('settle')
                ->label(fn (Expense $record): string => "Settle {$record->title} now")
                ->modalDescription(fn (Expense $record): string => 'Pays '.number_format(strlen((string) $record->title), 2).' pounds.')
                ->action(fn () => null),
            Action::make('close')->modalDescription(fn (): string => 'Nothing can be added after.')->action(fn () => null),
        ];
        $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['edit:settle' => $authority, 'edit:close' => $authority]]);

        expect($this->mcpTool('filament_settle_expense')->description)->toContain('Run the "Settle" action')->not->toContain('Pays')
            ->and($this->mcpTool('filament_close_expense')->description)->toContain('Nothing can be added after.');
    });
});

describe('a table row\'s form that asks for the record', function (): void {
    beforeEach(function (): void {
        $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['table:pay' => $authority]]);
        $this->paid = [];
    });

    it('is served, and held to the form of the row it acts on', function (): void {
        ExpenseResource::$recordActions = fn (): array => [
            Action::make('pay')
                ->schema(fn (Expense $record): array => $record->title === 'Taxi' ? [TextInput::make('fare')] : [TextInput::make('answer')])
                ->action(function (array $data): void {
                    $this->paid[] = $data;
                }),
        ];
        $taxi = Expense::query()->create(['title' => 'Taxi']);
        $pay = fn (array $data): ToolResult => $this->callMcpTool('filament_pay_expense', ['id' => $taxi->id, 'data' => $data], expenseAgent());

        expect($this->mcpTool('filament_pay_expense')->input->get('data')?->description)->toContain('answer')
            ->and($pay(['answer' => '9'])->structured['errors'] ?? [])->toHaveKey('data.answer')
            ->and($pay(['fare' => '9'])->isError)->toBeFalse()
            ->and($this->paid)->toBe([['fare' => '9']]);
    });

    it('is served with a field only some rows show, and treats it as an edit page\'s action does', function (string $entry, string $tool): void {
        $pay = Action::make(explode(':', $entry)[1])
            ->schema([TextInput::make('answer'), TextInput::make('fare')->visible(fn (Expense $record): bool => $record->title === 'Taxi')])
            ->action(function (array $data): void {
                $this->paid[] = $data;
            });
        ExpenseResource::$recordActions = ExpenseResource::$actions = fn (): array => [clone $pay];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => [$entry => ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']]]]);
        $run = fn (string $title): ToolResult => $this->callMcpTool($tool, ['id' => Expense::query()->create(['title' => $title])->id, 'fare' => '9'], expenseAgent());

        expect($this->mcpTool($tool)->input->get('fare')?->description)->toContain('Asked for only under some conditions.')
            ->and($run('Taxi')->isError)->toBeFalse()
            ->and($run('Hotel')->structured['errors']['fare'][0] ?? '')->toContain('does not show')
            ->and($this->paid)->toBe([['answer' => null, 'fare' => '9']]);
    })->with([
        'a row' => ['table:pay', 'filament_pay_expense'],
        'the edit page' => ['edit:refund', 'filament_refund_expense'],
    ]);

    it('is refused for a secret or a file the row\'s form asks for', function (Closure $field, string $message): void {
        ExpenseResource::$recordActions = fn (): array => [Action::make('pay')->schema(fn (Expense $record): array => [$field()])->action(fn () => null)];

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.ExpenseResource::class.':table:pay'][0]->message)->toContain($message);
    })->with([
        'a secret' => [fn (): TextInput => TextInput::make('pin')->password(), 'its form asks for a secret'],
        'a file' => [fn (): FileUpload => FileUpload::make('receipt'), 'its form asks for a file in [receipt]'],
    ]);
});

describe('a form that cannot be built without its record', function (): void {
    it('is a warning when expose = all found it, and says what stopped it', function (Closure $schema): void {
        Gate::policy(Expense::class, get_class(new class
        {
            public function viewAny(): bool
            {
                return true;
            }
        }));
        ExpenseResource::$recordActions = fn (): array => [
            Action::make('pay')->schema($schema)->action(fn () => null),
            Action::make('visit')->url('https://example.com'),
        ];
        config()->set('mcp-bridge.sources.filament.expose', 'all');
        config()->set('mcp-bridge.sources.filament.scopes', ['read' => 'panel:read', 'write' => 'panel:write']);

        $findings = collect(app(Linter::class)->lint(only: 'filament'))->where('code', 'MCP_BRIDGE_SOURCE_REFUSED');
        $found = $findings->firstWhere('subject', 'filament:'.ExpenseResource::class.':table:pay');

        expect($found?->level)->toBe('warning')
            ->and($found?->message)->toContain('cannot be read without a request', 'on null')->not->toContain('has no [pay]')
            ->and($found?->hint)->toContain('exclude')
            // A link is the panel being a panel, shown with --all alone.
            ->and($findings->pluck('subject')->all())->not->toContain('filament:'.ExpenseResource::class.':table:visit');
    })->with([
        'its fields' => [fn (Expense $record): array => [TextInput::make('answer')->placeholder($record->created_at->format('Y'))]],
        'whether a field shows' => [fn (): array => [TextInput::make('answer')->visible(fn (Expense $record): bool => $record->created_at->isToday())]],
    ]);
});

describe('a file an agent never sends', function (): void {
    /** Every place a form keeps a file, each of which saves in its own way. */
    function formWithFiles(bool $required = false): Closure
    {
        $file = fn (string $name): FileUpload => FileUpload::make($name)->disk('receipts')->required($required);

        return fn (): array => [
            // The form's own hook, clearing a file for an answer an agent gives.
            TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('receipt', null)),
            $file('receipt'),
            // As the media library's field saves: nothing in the data, everything through the relationship.
            $file('media')->dehydrated(false)
                ->loadStateFromRelationshipsUsing(fn (FileUpload $component) => $component->rawState(['m.pdf']))
                ->saveRelationshipsUsing(function (): void {
                    test()->saves = [...test()->saves, 'media'];
                }),
            Repeater::make('lines')->schema([
                TextInput::make('name'),
                $file('scan')->saveRelationshipsUsing(function (): void {
                    test()->saves = [...test()->saves, 'scan'];
                }),
            ]),
            Group::make([TextInput::make('note'), $file('photo')])->statePath('meta'),
        ];
    }

    /** @param list<string> $present the files the disk still has */
    function expenseWithFiles(array $present): Expense
    {
        Storage::fake('receipts');

        foreach ($present as $file) {
            Storage::disk('receipts')->put($file, 'x');
        }

        return Expense::query()->create([
            'title' => 'Taxi',
            'receipt' => 'r.pdf',
            'lines' => [['name' => 'Ride', 'scan' => 's.pdf']],
            'meta' => ['note' => 'Late', 'photo' => 'p.pdf'],
        ]);
    }

    beforeEach(function (): void {
        $this->saves = [];
        $this->withheld = ['withhold_input' => ['receipt', 'media', 'lines.*.scan', 'meta.photo']];
        $this->files = [
            'on the disk' => ['r.pdf', 's.pdf', 'p.pdf'],
            'gone from the disk' => [],
        ];
    });

    it('serves the form without the withheld files, and refuses it for one nobody withholds', function (): void {
        serveExpenseForm(formWithFiles(), $this->withheld);
        $shown = fn (string $tool): array => array_keys(array_filter($this->mcpTool($tool)->input->fields, fn (Field $field): bool => ! $field->hidden && in_array('filament:form', $field->origin, true)));

        expect($shown('filament_create_expense'))->toBe(['title', 'meta.note'])
            ->and($shown('filament_save_expense'))->toBe(['title', 'meta.note']);

        serveExpenseForm(formWithFiles(), ['withhold_input' => ['receipt', 'media', 'meta.photo']]);
        $this->refreshMcpTools();

        $this->assertToolRefused('filament:'.ExpenseResource::class.':edit:save', 'MCP_BRIDGE_SOURCE_REFUSED');
    });

    it('saves another field and leaves every file as it was', function (string $files, bool $required): void {
        serveExpenseForm(formWithFiles($required), $this->withheld);
        // The create would be refused for the files it requires.
        config()->set('mcp-bridge.sources.filament.actions.'.ExpenseResource::class, ['edit:save' => config('mcp-bridge.sources.filament.actions')[ExpenseResource::class]['edit:save']]);
        $expense = expenseWithFiles($this->files[$files]);

        $result = $this->callMcpTool('filament_save_expense', ['id' => $expense->id, 'title' => 'Train', 'meta' => ['note' => 'Paid']], expenseAgent());

        expect($result->isError)->toBeFalse($result->text)
            ->and($expense->refresh()->title)->toBe('Train')
            ->and($expense->receipt)->toBe('r.pdf')
            ->and($expense->lines)->toBe([['name' => 'Ride', 'scan' => 's.pdf']])
            ->and($expense->meta)->toEqual(['note' => 'Paid', 'photo' => 'p.pdf'])
            ->and($this->saves)->toBe([]);
    })->with(['on the disk', 'gone from the disk'])->with(['optional' => false, 'required' => true]);

    it('makes a record without them, and refuses a create that requires one', function (): void {
        serveExpenseForm(formWithFiles(), $this->withheld);

        $result = $this->callMcpTool('filament_create_expense', ['title' => 'Bus'], expenseAgent());

        expect($result->isError)->toBeFalse($result->text)
            ->and(Expense::query()->sole())->title->toBe('Bus')->receipt->toBeNull();

        serveExpenseForm(fn (): array => [TextInput::make('title'), FileUpload::make('receipt')->required()], ['withhold_input' => ['receipt']]);
        $this->refreshMcpTools();

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.ExpenseResource::class.':create:create'][0]->message)
            ->toContain('requires [receipt]', 'could never be submitted');
    });

    it('refuses a create whose list starts with an item nobody could fill', function (int $items, bool $served): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('title'),
            Repeater::make('lines')->schema([FileUpload::make('scan')->required()])->defaultItems($items),
        ], ['withhold_input' => ['lines']]);

        $served
            ? expect($this->callMcpTool('filament_create_expense', ['title' => 'Bus'], expenseAgent())->isError)->toBeFalse()
            : $this->assertToolRefused('filament:'.ExpenseResource::class.':create:create', 'MCP_BRIDGE_SOURCE_REFUSED');
    })->with([[1, false], [0, true]]);

    it('hands an action\'s own code the stored file, and nothing where there is none', function (string $files): void {
        $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses'], 'withhold_input' => ['receipt', 'media', 'lines', 'meta.photo']];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['edit:settle' => $authority, 'edit:file' => $authority, 'edit:edit' => $authority]]);
        ExpenseResource::$form = formWithFiles();
        $write = fn (array $data, Expense $record) => $record->update(['title' => $data['title'], 'receipt' => $data['receipt'], 'lines' => $data['lines'], 'meta' => $data['meta']]);
        ExpenseResource::$actions = fn (): array => [
            Action::make('settle')->schema(formWithFiles())->fillForm(fn (Expense $record): array => $record->attributesToArray())->action($write),
            Action::make('file')->schema([TextInput::make('title'), FileUpload::make('receipt')->disk('receipts')])->action(fn (array $data, Expense $record) => $record->update(['answer' => $data['title'].'|'.json_encode($data['receipt'])])),
            EditAction::make()->schema(formWithFiles()),
        ];
        $expense = expenseWithFiles($this->files[$files]);
        $agent = expenseAgent();

        foreach (['filament_settle_expense', 'filament_edit_expense'] as $tool) {
            $result = $this->callMcpTool($tool, ['id' => $expense->id, 'title' => $tool], $agent);

            expect($result->isError)->toBeFalse($result->text)
                ->and($expense->refresh()->title)->toBe($tool)
                ->and($expense->receipt)->toBe('r.pdf')
                ->and($expense->lines)->toBe([['name' => 'Ride', 'scan' => 's.pdf']])
                ->and($expense->meta)->toEqual(['note' => 'Late', 'photo' => 'p.pdf'])
                ->and($this->saves)->toBe([]);
        }

        $this->callMcpTool('filament_file_expense', ['id' => $expense->id, 'title' => 'Tram'], $agent);
        expect($expense->refresh()->answer)->toBe('Tram|null');
    })->with(['on the disk', 'gone from the disk']);

    it('refuses a list whose items turn out to hold one for this record, and saves without it', function (): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('title'),
            Repeater::make('lines')->schema(fn (?Expense $record): array => [TextInput::make('name'), ...($record?->exists ? [FileUpload::make('scan')->disk('receipts')] : [])]),
        ]);
        $expense = expenseWithFiles([]);
        $agent = expenseAgent();

        $sent = $this->callMcpTool('filament_save_expense', ['id' => $expense->id, 'lines' => [['name' => 'Ride']]], $agent);
        $saved = $this->callMcpTool('filament_save_expense', ['id' => $expense->id, 'title' => 'Tram'], $agent);

        expect(array_keys($sent->structured['errors'] ?? []))->toBe(['lines'])
            ->and($saved->isError)->toBeFalse($saved->text)
            ->and($expense->refresh()->title)->toBe('Tram')
            ->and($expense->lines)->toBe([['name' => 'Ride', 'scan' => 's.pdf']]);
    });

    it('refuses the list that holds one in a form built per record, which would lose it', function (): void {
        $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['edit:settle' => $authority]]);
        ExpenseResource::$form = fn (): array => [];
        ExpenseResource::$actions = fn (): array => [
            Action::make('settle')
                ->schema(fn (?Expense $record): array => [TextInput::make('title'), ...($record?->exists ? [Repeater::make('lines')->schema([TextInput::make('name'), FileUpload::make('scan')->disk('receipts')])] : [])])
                ->action(fn () => null),
        ];

        $result = $this->callMcpTool('filament_settle_expense', ['id' => expenseWithFiles([])->id, 'data' => ['lines' => [['name' => 'Ride']]]], expenseAgent());

        expect(array_keys($result->structured['errors'] ?? []))->toBe(['data.lines']);
    });
});

describe('an answer to one field of a form', function (): void {
    /** Kept in cents and shown in pounds, so filling the form twice would divide it twice. */
    function pounds(string $name): TextInput
    {
        return TextInput::make($name)
            ->numeric()
            ->minValue(0)
            ->formatStateUsing(fn (int|float|string|null $state): ?float => $state === null ? null : $state / 100)
            ->dehydrateStateUsing(fn (int|float|string|null $state): ?int => $state === null ? null : (int) ($state * 100));
    }

    /** A field of each kind that keeps its value in its own way. */
    function formOfGroups(): Closure
    {
        return fn (): array => [
            TextInput::make('title'),
            pounds('answer'),
            Repeater::make('lines')->schema([TextInput::make('name'), pounds('price')]),
            Section::make('Terms')->statePath('meta')->schema([
                Toggle::make('paid'),
                pounds('limit'),
                Hidden::make('source'),
                TagsInput::make('tags'),
                // Shown in hours and never saved, it writes the minutes that are.
                TextInput::make('hours')->numeric()->dehydrated(false)
                    ->formatStateUsing(fn (Get $get): int|float => ((int) $get('minutes')) / 60)
                    ->afterStateUpdated(fn (Set $set, int|float|string|null $state) => $set('minutes', (int) ($state * 60))),
                TextInput::make('minutes')->numeric(),
                Group::make([TextInput::make('size'), TextInput::make('weight')])->statePath('font'),
            ]),
        ];
    }

    /**
     * The same form as an edit page's own, as an action's that fills it from
     * the record, and as one built for the record, which takes its answers
     * under `data`.
     */
    dataset('forms', [
        'the edit page\'s' => ['filament_save_expense', false],
        'an action\'s' => ['filament_settle_expense', false],
        'one built per record' => ['filament_adjust_expense', true],
    ]);

    beforeEach(function (): void {
        $form = formOfGroups();
        $settle = fn (string $name, Closure $schema): Action => Action::make($name)
            ->schema($schema)
            ->fillForm(fn (Expense $record): array => $record->attributesToArray())
            ->action(fn (array $data, Expense $record) => $record->update($data));
        serveExpenseForm($form);
        ExpenseResource::$actions = fn (): array => [
            $settle('settle', fn (): array => $form()),
            $settle('adjust', fn (Expense $record): array => $record->exists ? $form() : [TextInput::make('title')]),
        ];
        $authority = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']];
        config()->set('mcp-bridge.sources.filament.actions.'.ExpenseResource::class, ['create:create' => $authority, 'edit:save' => $authority, 'edit:settle' => $authority, 'edit:adjust' => $authority]);

        $this->saved = [
            'title' => 'Taxi',
            'answer' => '1000',
            'lines' => [['name' => 'Ride', 'price' => 700]],
            'meta' => ['paid' => true, 'limit' => 5000, 'source' => 'import', 'tags' => ['a', 'b'], 'minutes' => 90, 'font' => ['size' => '18', 'weight' => '700']],
        ];
        $this->expense = Expense::query()->create($this->saved);
        $this->send = fn (string $tool, bool $perRecord, array $answers): ToolResult => $this->callMcpTool(
            $tool,
            ['id' => $this->expense->id, ...($perRecord ? ['data' => $answers] : $answers)],
            expenseAgent(),
        );
    });

    it('leaves every other field as the record has it', function (string $tool, bool $perRecord, array $answers, array $changed): void {
        $result = ($this->send)($tool, $perRecord, $answers);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->only(array_keys($this->saved)))->toEqual(array_replace_recursive($this->saved, $changed));
    })->with('forms')->with([
        'at the top' => [['title' => 'Bus'], ['title' => 'Bus']],
        'in a group' => [['meta' => ['paid' => false]], ['meta' => ['paid' => false]]],
        'in a group of a group' => [['meta' => ['font' => ['size' => '20']]], ['meta' => ['font' => ['size' => '20']]]],
        'an empty group' => [['title' => 'Bus', 'meta' => []], ['title' => 'Bus']],
        // Saved as it was typed, not as a stored value is shown.
        'shown in another unit' => [['answer' => 25, 'meta' => ['limit' => 60]], ['answer' => '2500', 'meta' => ['limit' => 6000]]],
        'that writes another when updated' => [['meta' => ['hours' => 3]], ['meta' => ['minutes' => 180]]],
    ]);

    it('takes a list whole, and an item\'s fields as they were typed', function (string $tool, bool $perRecord): void {
        $result = ($this->send)($tool, $perRecord, ['lines' => [['name' => 'Fare', 'price' => 12], ['name' => 'Tip', 'price' => 1]], 'meta' => ['tags' => ['c']]]);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->lines)->toEqual([['name' => 'Fare', 'price' => 1200], ['name' => 'Tip', 'price' => 100]])
            ->and($this->expense->meta)->toEqual([...$this->saved['meta'], 'tags' => ['c']]);

        ($this->send)($tool, $perRecord, ['lines' => [], 'meta' => ['tags' => []]]);

        expect($this->expense->refresh()->lines)->toBe([])
            ->and($this->expense->meta)->toEqual([...$this->saved['meta'], 'tags' => []]);
    })->with('forms');

    it('is held to its own limits, and named where it was sent', function (string $tool, bool $perRecord): void {
        $keyedAs = $perRecord ? 'data.' : '';

        expect(array_keys(($this->send)($tool, $perRecord, ['meta' => ['limit' => -1]])->structured['errors'] ?? []))->toBe(["{$keyedAs}meta.limit"])
            // By the item's place, since an agent never sees the key Filament gives it.
            ->and(array_keys(($this->send)($tool, $perRecord, ['lines' => [['price' => 1], ['price' => -1]]])->structured['errors'] ?? []))->toBe(["{$keyedAs}lines.1.price"])
            ->and($this->expense->refresh()->only(array_keys($this->saved)))->toEqual($this->saved);
    })->with('forms');

    it('keeps the defaults of the others on a create page, in a group and in a list\'s item', function (): void {
        serveExpenseForm(fn (): array => [
            Group::make([TextInput::make('note')->default('None'), Toggle::make('paid')->default(true)])->statePath('meta'),
            Repeater::make('lines')->default([['name' => 'Example']])->schema([TextInput::make('name'), TextInput::make('count')->default(1)]),
        ]);

        $this->callMcpTool('filament_create_expense', ['meta' => ['note' => 'Late'], 'lines' => [['name' => 'Fare']]], expenseAgent());

        expect(Expense::query()->latest('id')->first())
            ->meta->toEqual(['note' => 'Late', 'paid' => true])
            ->lines->toEqual([['name' => 'Fare', 'count' => 1]]);
    });

    it('fires an item\'s hooks as typing into it does, before the list\'s own', function (): void {
        serveExpenseForm(fn (): array => [
            Repeater::make('lines')
                ->schema([
                    TextInput::make('name')->afterStateUpdated(fn (Set $set, string $state) => $set('code', strtoupper($state))),
                    TextInput::make('code'),
                ])
                ->afterStateUpdated(fn (Set $set, array $state) => $set('answer', implode(',', array_column($state, 'code')))),
            TextInput::make('answer'),
        ]);

        $this->expense->update(['lines' => []]);

        ($this->send)('filament_save_expense', false, ['lines' => [['name' => 'a'], ['name' => 'b', 'code' => 'Own']]]);

        expect($this->expense->refresh()->lines)->toEqual([['name' => 'a', 'code' => 'A'], ['name' => 'b', 'code' => 'Own']])
            ->and($this->expense->answer)->toBe('A,Own');
    });

    it('fires no hook for an answer the form holds already, as a browser sends none', function (): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('answer', null)),
            TextInput::make('answer'),
        ]);

        ($this->send)('filament_save_expense', false, ['title' => 'Taxi']);

        expect($this->expense->refresh()->answer)->toBe('1000');

        ($this->send)('filament_save_expense', false, ['title' => 'Bus']);

        expect($this->expense->refresh()->answer)->toBeNull();
    });

    it('is given again when a field above it reset it, though the record had it', function (): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('answer', null)),
            TextInput::make('answer'),
        ]);

        ($this->send)('filament_save_expense', false, ['title' => 'Bus', 'answer' => '1000']);

        expect($this->expense->refresh()->only(['title', 'answer']))->toBe(['title' => 'Bus', 'answer' => '1000']);
    });

    it('is given after a field above it reset it, a list as well', function (): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('meta.tags', [])),
            Group::make([TagsInput::make('tags')])->statePath('meta'),
        ]);

        ($this->send)('filament_save_expense', false, ['title' => 'Bus', 'meta' => ['tags' => ['c']]]);

        expect($this->expense->refresh()->meta)->toEqual(['tags' => ['c']]);
    });

    it('reaches a field another answer brings into the form', function (): void {
        serveExpenseForm(fn (): array => [
            Section::make()->statePath('meta')->schema(fn (Get $get): array => $get('title') === 'Flight' ? [TextInput::make('seat')] : [TextInput::make('note')]),
            TextInput::make('title'),
        ]);

        $result = ($this->send)('filament_save_expense', false, ['title' => 'Flight', 'meta' => ['seat' => '4A']]);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->meta)->toEqual(['seat' => '4A']);
    });

    it('changes and clears choices kept in a relationship, and the fields of a related record', function (Closure $choices): void {
        // Filament asks for distinct rows, and PostgreSQL compares no json.
        Schema::dropColumns('expenses', ['lines', 'meta']);
        serveExpenseForm(fn (): array => [
            TextInput::make('title'),
            $choices(),
            Group::make([TextInput::make('title'), TextInput::make('answer')])->relationship('parent'),
        ]);
        $others = collect(['Bus', 'Tram', 'Hotel'])->map(fn (string $title): Expense => Expense::query()->create(['title' => $title, 'answer' => 'kept']));
        $this->expense->parent()->associate($others[2])->save();
        $this->expense->related()->attach([$others[0]->id, $others[1]->id]);
        $related = fn (array $answers): array => [($this->send)('filament_save_expense', false, $answers)->isError, $this->expense->related()->pluck('expenses.id')->all()];

        expect($related(['title' => 'Cab']))->toBe([false, [$others[0]->id, $others[1]->id]])
            ->and($related(['related' => [(string) $others[2]->id]]))->toBe([false, [$others[2]->id]])
            ->and($related(['related' => []]))->toBe([false, []])
            ->and($related(['parent' => ['title' => 'Inn']]))->toBe([false, []])
            ->and($others[2]->refresh()->only(['title', 'answer']))->toBe(['title' => 'Inn', 'answer' => 'kept']);
    })->with([
        'a select' => [fn (): Select => Select::make('related')->relationship('related', 'title')->multiple()],
        'a checkbox list' => [fn (): CheckboxList => CheckboxList::make('related')->relationship('related', 'title')],
    ]);

    it('makes the rows a list keeps in a relationship, and refuses one that would replace saved rows', function (): void {
        serveExpenseForm(fn (): array => [TextInput::make('title'), Repeater::make('parts')->relationship()->schema([TextInput::make('title')])]);
        $send = fn (array $answers): ToolResult => ($this->send)('filament_save_expense', false, $answers);

        expect(toolNamed('filament_save_expense', app(ManifestCompiler::class)->compile())->input->get('parts')?->unexpressible)->toContain('it makes new records, and is taken only while the record has none saved');

        expect($send(['parts' => [['title' => 'Fare'], ['title' => 'Tip']]])->isError)->toBeFalse()
            ->and($this->expense->parts()->pluck('title')->all())->toBe(['Fare', 'Tip']);

        $saved = $this->expense->parts()->pluck('id')->all();

        foreach ([[['title' => 'Other']], []] as $rows) {
            expect($send(['parts' => $rows])->structured['errors']['parts'][0] ?? '')->toStartWith('[parts] lists saved records')->toContain('leave it out');
        }

        expect($send(['title' => 'Cab'])->isError)->toBeFalse()
            ->and($this->expense->parts()->pluck('id')->all())->toBe($saved);
    });

    it('is refused for a list that is not one, which would empty it', function (mixed $sent, string $field, string $says): void {
        serveExpenseForm(fn (): array => [
            Repeater::make('lines')->schema([TextInput::make('name')]),
            Builder::make('meta')->blocks([Block::make('note')->schema([TextInput::make('text')])]),
        ]);
        $this->expense->update(['meta' => [['type' => 'note', 'data' => ['text' => 'Late']]]]);

        expect(($this->send)('filament_save_expense', false, [$field => $sent])->structured['errors'][$field][0] ?? '')->toContain($says)
            ->and($this->expense->refresh()->lines)->toEqual([['name' => 'Ride', 'price' => 700]])
            ->and($this->expense->meta)->toEqual([['type' => 'note', 'data' => ['text' => 'Late']]]);
    })->with([
        'text' => ['Ride', 'lines', 'a list of objects'],
        'a list of texts' => [['Ride'], 'lines', 'a list of objects'],
        'a block it has not' => [[['type' => 'image', 'data' => []]], 'meta', 'offers the blocks: note'],
    ]);

    it('fills a builder\'s blocks and a list of single values', function (): void {
        serveExpenseForm(fn (): array => [
            Repeater::make('lines')->simple(pounds('price')),
            Builder::make('meta')->blocks([Block::make('note')->schema([pounds('fee'), TextInput::make('text')->default('None')])]),
        ]);

        $this->expense->update(['lines' => [700], 'meta' => []]);
        // Single values as they are read, or each keyed by its field as the tool describes an item.
        $result = ($this->send)('filament_save_expense', false, ['lines' => [3, ['price' => 4]], 'meta' => [['type' => 'note', 'data' => ['fee' => 2]]]]);

        expect($this->mcpTool('filament_save_expense')->input->get('lines.*.price'))->not->toBeNull()
            ->and($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->lines)->toEqual([300, 400])
            ->and($this->expense->meta)->toEqual([['type' => 'note', 'data' => ['fee' => 200, 'text' => 'None']]]);
    });

    it('is refused by name when the form has no such field for an agent, inside a group as at the top', function (string $tool, bool $perRecord, array $answers, string $path): void {
        $result = ($this->send)($tool, $perRecord, ['title' => 'Bus', ...$answers]);

        expect(array_keys($result->structured['errors'] ?? []))->toBe([$perRecord ? "data.{$path}" : $path])
            ->and($this->expense->refresh()->only(array_keys($this->saved)))->toEqual($this->saved);
    })->with('forms')->with([
        'a Hidden one' => [['meta' => ['source' => 'agent']], 'meta.source'],
        'one it has not' => [['meta' => ['font' => ['colour' => 'red']]], 'meta.font.colour'],
        'nothing for a group' => [['meta' => null], 'meta'],
    ]);

    it('is refused for a field the form does not show for these answers, and taken with the answer that shows it', function (): void {
        // Hidden by a layout two levels up, and named again by one shown for other answers.
        $when = fn (string $title, TextInput $seat): Section => Section::make($title)
            ->statePath('meta')
            ->visible(fn (Get $get): bool => $get('title') === $title)
            ->schema([Group::make([$seat])]);
        serveExpenseForm(fn (): array => [
            TextInput::make('title'),
            // Saved even while it is hidden, so an answer for it would be.
            TextInput::make('answer')->visible(fn (Get $get): bool => $get('title') === 'Flight')->dehydratedWhenHidden(),
            $when('Flight', TextInput::make('seat')),
            $when('Train', TextInput::make('seat')->dehydrateStateUsing(fn (?string $state): string => "Car {$state}")),
        ]);
        $this->expense->update(['meta' => ['seat' => '4A']]);
        $send = fn (array $answers): ToolResult => ($this->send)('filament_save_expense', false, $answers);
        $saved = fn (): array => $this->expense->refresh()->only(['title', 'meta']);

        expect($send(['answer' => '5'])->structured['errors']['answer'][0] ?? '')->toContain('does not show')
            ->and($this->expense->refresh()->answer)->toBe('1000')
            ->and($send(['title' => 'Cab', 'meta' => ['seat' => '9C']])->structured['errors']['meta.seat'][0] ?? '')->toContain('does not show')
            ->and($saved())->toBe(['title' => 'Taxi', 'meta' => ['seat' => '4A']])
            // What was read goes back unharmed.
            ->and($send(['title' => 'Cab', 'meta' => ['seat' => '4A']])->isError)->toBeFalse()
            ->and($saved())->toBe(['title' => 'Cab', 'meta' => ['seat' => '4A']])
            ->and($send(['meta' => ['seat' => '9C'], 'title' => 'Flight'])->isError)->toBeFalse()
            ->and($saved())->toBe(['title' => 'Flight', 'meta' => ['seat' => '9C']])
            ->and($send(['title' => 'Train', 'meta' => ['seat' => '7']])->isError)->toBeFalse()
            ->and($saved())->toBe(['title' => 'Train', 'meta' => ['seat' => 'Car 7']]);
    });

    it('is refused for a value the form held when another answer closes its field, which would lose it', function (Closure $seat, string $says): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('title'),
            Section::make()->statePath('meta')->schema([TextInput::make('note'), $seat(TextInput::make('seat'))]),
        ]);
        $this->expense->update(['meta' => ['note' => 'Late', 'seat' => '4A']]);
        $send = fn (array $answers): ToolResult => ($this->send)('filament_save_expense', false, $answers);

        expect($send(['title' => 'Cab', 'meta' => ['seat' => '4A']])->structured['errors']['meta.seat'][0] ?? '')->toContain($says)
            ->and($this->expense->refresh()->meta)->toEqual(['note' => 'Late', 'seat' => '4A'])
            ->and($send(['title' => 'Bus', 'meta' => ['seat' => '4A']])->isError)->toBeFalse()
            ->and($this->expense->refresh()->meta)->toEqual(['note' => 'Late', 'seat' => '4A']);
    })->with([
        'hides it' => [fn (TextInput $seat): TextInput => $seat->visible(fn (Get $get): bool => $get('../title') !== 'Cab'), 'does not show'],
        'disables it' => [fn (TextInput $seat): TextInput => $seat->disabled(fn (Get $get): bool => $get('../title') === 'Cab'), 'is disabled'],
    ]);

    it('is taken for a field another answer disables when the form saves it all the same', function (): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('title'),
            Section::make()->statePath('meta')->schema([TextInput::make('note'), TextInput::make('seat')->disabled(fn (Get $get): bool => $get('../title') === 'Cab')->dehydrated()]),
        ]);
        $this->expense->update(['meta' => ['note' => 'Late', 'seat' => '4A']]);

        expect(($this->send)('filament_save_expense', false, ['title' => 'Cab', 'meta' => ['seat' => '4A']])->isError)->toBeFalse()
            ->and($this->expense->refresh()->meta)->toEqual(['note' => 'Late', 'seat' => '4A']);
    });

    it('is taken back as a list was read, single values and fields left empty included', function (Closure $list, array $saved, array $sent): void {
        serveExpenseForm(fn (): array => [TextInput::make('title'), $list()->disabled(fn (?Expense $record): bool => $record?->title === 'Taxi')]);
        $this->expense->update(['lines' => $saved]);

        expect(($this->send)('filament_save_expense', false, ['lines' => $sent])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toEqual($saved)
            ->and(array_keys(($this->send)('filament_save_expense', false, ['lines' => [...$sent, ...$sent]])->structured['errors'] ?? []))->toBe(['lines']);
    })->with([
        'single values' => [fn (): Repeater => Repeater::make('lines')->simple(TextInput::make('id')), ['a', 'b'], ['a', 'b']],
        'single values keyed by their field' => [fn (): Repeater => Repeater::make('lines')->simple(TextInput::make('id')), ['a', 'b'], [['id' => 'a'], ['id' => 'b']]],
        'without a field the form holds empty' => [fn (): Repeater => Repeater::make('lines')->schema([TextInput::make('name'), TagsInput::make('tags')]), [['name' => 'Ride', 'tags' => []]], [['name' => 'Ride']]],
        'without a group the form holds empty' => [
            fn (): Repeater => Repeater::make('lines')->schema([TextInput::make('name'), Group::make([TextInput::make('en'), Group::make([TagsInput::make('tags')])->statePath('more')])->statePath('text')]),
            [['name' => 'Ride', 'text' => ['en' => null, 'more' => ['tags' => []]]]],
            [['name' => 'Ride']],
        ],
    ]);

    it('is refused for a field a list\'s item closes, unless it is empty', function (Closure $list, Closure $as, Closure $size, string $says): void {
        serveExpenseForm(fn (): array => $list([TextInput::make('kind'), $size(TextInput::make('size'))]));
        $this->expense->update(['lines' => []]);
        $send = fn (array $items): ToolResult => ($this->send)('filament_save_expense', false, ['lines' => $as($items)]);
        $errors = $send([['kind' => 'bag', 'size' => 3]])->structured['errors'] ?? [];

        expect(array_keys($errors)[0] ?? '')->toStartWith('lines.0.')->toEndWith('.size')
            ->and($errors[array_key_first($errors)][0] ?? '')->toContain($says)
            ->and($send([['kind' => 'box', 'size' => 3], ['kind' => 'bag', 'size' => null]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->lines)->toEqual($as([['kind' => 'box', 'size' => 3], ['kind' => 'bag']]))
            // The size another item had is no reason to lose this one's.
            ->and($send([['kind' => 'bag', 'size' => 3]])->isError)->toBeTrue()
            ->and($this->expense->refresh()->lines)->toEqual($as([['kind' => 'box', 'size' => 3], ['kind' => 'bag']]));
    })->with('lists')->with([
        'by hiding it' => [fn (TextInput $size): TextInput => $size->visible(fn (Get $get): bool => $get('kind') === 'box'), 'does not show'],
        'by disabling it' => [fn (TextInput $size): TextInput => $size->disabled(fn (Get $get): bool => $get('kind') !== 'box'), 'is disabled'],
    ]);

    it('leaves one filled from the signed-in person as it is on a record, and its group\'s others to the agent', function (): void {
        config()->set('mcp-bridge.security.fill_from_auth', ['meta.minutes']);

        $result = ($this->send)('filament_save_expense', false, ['meta' => ['minutes' => 5, 'paid' => false]]);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->meta)->toEqual([...$this->saved['meta'], 'paid' => false]);
    });

    /** A list whose items hold what an agent cannot fill, as a Repeater's items and as a Builder's blocks. */
    dataset('lists', [
        'a repeater' => [
            fn (array $item): array => [Repeater::make('lines')->schema($item)],
            fn (array $items): array => $items,
        ],
        'a repeater in a repeater' => [
            fn (array $item): array => [Repeater::make('lines')->schema([Repeater::make('parts')->schema($item)])],
            fn (array $items): array => [['parts' => $items]],
        ],
        'a builder' => [
            fn (array $item): array => [Builder::make('lines')->blocks([Block::make('fare')->schema($item)])],
            fn (array $items): array => array_map(fn (array $item): array => ['type' => 'fare', 'data' => $item], $items),
        ],
    ]);

    it('refuses what an agent cannot fill in a list\'s items, and takes it back as it was read', function (Closure $list, Closure $as): void {
        $item = fn (): array => [
            Hidden::make('key'),
            TextInput::make('count')->afterStateUpdated(fn (Set $set, int|string|null $state) => $set('total', (int) $state * 5)),
            TextInput::make('total')->disabled()->dehydrated(),
        ];
        serveExpenseForm(fn (): array => $list($item()));
        $saved = $as([['key' => 'k1', 'count' => 1, 'total' => 5]]);
        $this->expense->update(['lines' => $saved]);
        $send = fn (array $items): ToolResult => ($this->send)('filament_save_expense', false, ['lines' => $as($items)]);

        foreach ([['key' => 'mine'], ['total' => 99], ['colour' => 'red'], ['a.b' => 1]] as $extra) {
            // The one that was there, as it was read, and a new one.
            $errors = ($this->send)('filament_save_expense', false, ['lines' => [...$saved, ...$as([['count' => 2, ...$extra]])]])->structured['errors'] ?? [];

            expect(array_keys($errors)[0] ?? '')->toStartWith('lines.1.')->toEndWith((string) key($extra))
                ->and($this->expense->refresh()->lines)->toEqual($saved);
        }

        // Read, changed and sent back whole: the form works the total out again.
        $result = $send([['key' => 'k1', 'count' => 3, 'total' => 5], ['count' => 2]]);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->lines)->toEqual($as([['key' => 'k1', 'count' => 3, 'total' => 15], ['key' => null, 'count' => 2, 'total' => 10]]));
    })->with('lists');

    it('names in a list what its items hold and an agent cannot fill', function (): void {
        serveExpenseForm(fn (): array => [Repeater::make('lines')->schema([
            Hidden::make('key'),
            TextInput::make('name'),
            TextInput::make('total')->disabled()->dehydrated(),
            TextInput::make('code')->disabled(fn (?Expense $record): bool => $record !== null),
        ])]);
        $input = $this->mcpTool('filament_save_expense')->input;

        expect($input->get('lines.*.total')?->hidden)->toBeTrue()
            ->and($input->get('lines.*.name')?->hidden)->toBeFalse()
            ->and(described($input->get('lines.*.code')))->toContain('it can be disabled')
            ->and(described($input->get('lines')))->toContain('its items hold [key, total], which no agent fills')->toContain('add an item or take one out in a call of its own');
    });

    it('says in a list what a closure can keep from an agent in its items, and which buttons are not there', function (Closure $close, array $told, array $untold): void {
        $code = fn (): TextInput => TextInput::make('code')->disabled(fn (?Expense $record): bool => $record !== null)->dehydrated();

        foreach ([
            Repeater::make('lines')->schema([TextInput::make('name'), $code()]),
            Builder::make('lines')->blocks([Block::make('note')->schema([TextInput::make('code')]), Block::make('fare')->schema([TextInput::make('name'), $code()])]),
        ] as $list) {
            serveExpenseForm(fn (): array => [$close($list)]);
            $description = described($this->mcpTool('filament_save_expense')->input->get('lines'));

            foreach (['its items hold [code]', ...$told] as $words) {
                expect($description)->toContain($words);
            }

            expect($description)->not->toContain(...$untold);
        }
    })->with([
        'every button' => [fn (Component $list): Component => $list, ['in a call of its own'], ['nobody']],
        'none to delete or move one' => [fn (Component $list): Component => $list->deletable(false)->reorderable(false), ['nobody can delete or move an item'], ['in a call of its own']],
        'none at all' => [fn (Component $list): Component => $list->addable(false)->deletable(false)->reorderable(false), ['nobody can add, delete or move an item'], ['in a call of its own']],
    ]);

    it('describes the fields a list\'s item holds in a group or a layout, and refuses a secret there', function (): void {
        $form = fn (TextInput ...$secret): Closure => fn (): array => [Repeater::make('lines')->schema([
            Fieldset::make('Name')->schema([TextInput::make('name.en')->label('English'), TextInput::make('name.ar')]),
            Group::make([TextInput::make('size'), Hidden::make('key'), ...$secret])->statePath('box'),
            Section::make()->disabled()->schema([TextInput::make('total')]),
        ])];
        serveExpenseForm($form());
        $input = $this->mcpTool('filament_save_expense')->input;
        $offered = array_keys(array_filter($input->fields, fn (Field $field): bool => str_starts_with($field->path, 'lines.') && ! $field->hidden));

        expect($offered)->toEqualCanonicalizing(['lines.*.name.en', 'lines.*.name.ar', 'lines.*.box.size'])
            ->and($input->get('lines.*.name.en')?->description)->toContain('English')
            ->and(described($input->get('lines')))->toContain('its items hold [box.key], which no agent fills');

        serveExpenseForm($form(TextInput::make('pin')->password()));

        expect(app(ManifestCompiler::class)->compile()->refusals['filament:'.ExpenseResource::class.':edit:save'][0]->message)->toContain('lines.box.pin: the form marks it as a password');
    });

    it('names an item by its place in what the form says of it as well', function (): void {
        serveExpenseForm(fn (): array => [Repeater::make('lines')->schema([
            TextInput::make('name'),
            TextInput::make('price')->rule(fn (TextInput $component): Closure => fn (string $attribute, mixed $value, Closure $fail) => $fail("{$component->getStatePath()} is too much.")),
        ])]);

        $errors = ($this->send)('filament_save_expense', false, ['lines' => [['name' => 'Fare'], ['price' => 9]]])->structured['errors'];

        expect($errors['lines.1.price'][0] ?? '')->toContain('lines.1.price is too much');
    });

    it('reaches a field that another one\'s hook brings into the form', function (): void {
        serveExpenseForm(fn (): array => [
            Section::make()->statePath('meta')->schema(fn (Get $get): array => $get('answer') === 'seated' ? [TextInput::make('seat')] : [TextInput::make('note')]),
            TextInput::make('title')->afterStateUpdated(fn (Set $set, ?string $state) => $set('answer', $state === 'Flight' ? 'seated' : null)),
            Hidden::make('answer'),
        ]);

        $result = ($this->send)('filament_save_expense', false, ['title' => 'Flight', 'meta' => ['seat' => '4A']]);

        expect($result->isError)->toBeFalse($result->text)
            ->and($this->expense->refresh()->meta)->toEqual(['seat' => '4A']);
    });

    it('is taken beside a file in its group, which is refused by name and left as it was', function (): void {
        ExpenseResource::$form = fn (): array => [];
        ExpenseResource::$actions = fn (): array => [
            Action::make('adjust')
                ->schema(fn (?Expense $record): array => [Group::make([TextInput::make('note'), ...($record?->exists ? [FileUpload::make('photo')->disk('receipts')] : [])])->statePath('meta')])
                ->fillForm(fn (Expense $record): array => $record->attributesToArray())
                ->action(fn (array $data, Expense $record) => $record->update($data)),
        ];
        Storage::fake('receipts');
        $this->expense->update(['meta' => ['note' => 'Late', 'photo' => 'p.pdf']]);

        $refused = ($this->send)('filament_adjust_expense', true, ['meta' => ['photo' => 'other.pdf']]);
        $taken = ($this->send)('filament_adjust_expense', true, ['meta' => ['note' => 'Paid']]);

        expect(array_keys($refused->structured['errors'] ?? []))->toBe(['data.meta.photo'])
            ->and($taken->isError)->toBeFalse($taken->text)
            ->and($this->expense->refresh()->meta)->toEqual(['note' => 'Paid', 'photo' => 'p.pdf']);
    });

    it('never reaches a withheld field through a name with a dot in it', function (): void {
        config()->set('mcp-bridge.sources.filament.actions.'.ExpenseResource::class.'.edit:save.withhold_input', ['meta.font.size']);

        $result = ($this->send)('filament_save_expense', false, ['meta' => ['font.size' => '20', 'font' => ['weight' => '400']]]);

        expect($result->isError)->toBeTrue()
            ->and($this->expense->refresh()->meta)->toEqual($this->saved['meta']);
    });
});

describe('a field the form disables', function (): void {
    /** One the form always disables, saved all the same, as a total its own code works out is. */
    function totalField(): TextInput
    {
        return TextInput::make('answer')->disabled()->dehydrated();
    }

    beforeEach(function (): void {
        $this->expense = Expense::query()->create(['title' => 'Taxi', 'answer' => '10', 'meta' => ['size' => 'M', 'note' => 'Late']]);
        $this->send = fn (array $answers): ToolResult => $this->callMcpTool('filament_save_expense', ['id' => $this->expense->id, ...$answers], expenseAgent());
    });

    it('is not an input, and is refused by name when sent', function (Closure $form, array $answers, string $path): void {
        serveExpenseForm($form);

        expect($this->mcpTool('filament_save_expense')->input->get($path)?->hidden)->toBeTrue()
            ->and($this->mcpTool('filament_save_expense')->input->get('title')?->hidden)->toBeFalse();

        $result = ($this->send)($answers);

        expect(array_keys($result->structured['errors'] ?? []))->toBe([$path])
            ->and($result->structured['errors'][$path][0])->toContain('disabled')
            ->and($this->expense->refresh()->only(['title', 'answer', 'meta']))->toEqual(['title' => 'Taxi', 'answer' => '10', 'meta' => ['size' => 'M', 'note' => 'Late']])
            ->and(($this->send)(['title' => 'Bus'])->isError)->toBeFalse()
            ->and($this->expense->refresh()->only(['title', 'answer', 'meta']))->toEqual(['title' => 'Bus', 'answer' => '10', 'meta' => ['size' => 'M', 'note' => 'Late']]);
    })->with([
        'itself' => [fn (): array => [TextInput::make('title'), totalField()], ['answer' => '99'], 'answer'],
        'on this page' => [fn (): array => [TextInput::make('title'), TextInput::make('answer')->disabledOn('edit')], ['title' => 'Bus', 'answer' => '99'], 'answer'],
        'with what is around it' => [fn (): array => [TextInput::make('title'), Section::make()->disabled()->schema([TextInput::make('answer')])], ['answer' => '99'], 'answer'],
        'in a group' => [fn (): array => [TextInput::make('title'), Group::make([TextInput::make('size')->disabled()->dehydrated(), TextInput::make('note')])->statePath('meta')], ['meta' => ['size' => 'L']], 'meta.size'],
        'a list' => [fn (): array => [TextInput::make('title'), TagsInput::make('lines')->disabled()], ['lines' => ['a']], 'lines'],
    ]);

    it('is known by the action its form opens in, as disabledOn() asks', function (string $entry): void {
        ExpenseResource::$form = fn (): array => [];
        ExpenseResource::$recordActions = ExpenseResource::$actions = fn (): array => [
            Action::make('edit')->schema([TextInput::make('title'), TextInput::make('answer')->disabledOn('edit'), TextInput::make('receipt')->disabledOn('create')]),
        ];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => [$entry => ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']]]]);
        $input = $this->mcpTool('filament_edit_expense')->input;

        expect($input->get('answer')?->hidden)->toBeTrue()
            ->and($input->get('receipt')?->hidden)->toBeFalse();
    })->with(['on a row' => ['table:edit'], 'on a page' => ['edit:edit']]);

    it('is taken as the record has it, and nothing follows from it', function (Closure $total, mixed $held, array $sent): void {
        serveExpenseForm(fn (): array => [
            TextInput::make('title')->afterStateUpdated(fn (Set $set) => $set('answer', '20')),
            $total(TextInput::make('answer'))->dehydrated()->afterStateUpdated(fn (Set $set) => $set('meta.note', 'Cleared')),
            Group::make([TextInput::make('size'), TextInput::make('note')])->statePath('meta'),
        ]);
        $this->expense->update(['answer' => $held]);

        foreach ($sent as $same) {
            expect(($this->send)(['answer' => $same])->isError)->toBeFalse()
                ->and($this->expense->refresh()->only(['answer', 'meta']))->toEqual(['answer' => $held, 'meta' => ['size' => 'M', 'note' => 'Late']]);
        }

        expect(($this->send)(['answer' => '99'])->isError)->toBeTrue()
            // What the form works out for the other answers stands.
            ->and(($this->send)(['title' => 'Bus', 'answer' => $sent[0]])->isError)->toBeFalse()
            ->and($this->expense->refresh()->answer)->toBe('20');
    })->with([
        'disabled' => [fn (TextInput $field): TextInput => $field->disabled(fn (?Expense $record): bool => $record !== null)],
        'hidden' => [fn (TextInput $field): TextInput => $field->hidden(fn (?Expense $record): bool => $record !== null)->dehydratedWhenHidden()],
    ])->with([
        'a number' => ['10', ['10', 10]],
        'an amount' => ['10.00', ['10.00', 10]],
        'nothing' => [null, [null]],
    ]);

    it('is not required by an edit action, which opens with the record\'s own values', function (): void {
        ExpenseResource::$form = fn (): array => [];
        ExpenseResource::$actions = fn (): array => [EditAction::make()->schema([TextInput::make('title')->required(), TextInput::make('receipt')])];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['edit:edit' => ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']]]]);

        expect($this->mcpTool('filament_edit_expense')->input->get('title')?->required)->toBeFalse()
            ->and($this->callMcpTool('filament_edit_expense', ['id' => $this->expense->id, 'receipt' => 'r'], expenseAgent())->isError)->toBeFalse()
            ->and($this->expense->refresh()->only(['title', 'receipt']))->toBe(['title' => 'Taxi', 'receipt' => 'r'])
            ->and($this->callMcpTool('filament_edit_expense', ['id' => $this->expense->id, 'title' => ''], expenseAgent())->structured['errors'] ?? [])->toHaveKey('title');
    });

    it('is refused without the choices it offers, since none can be taken', function (): void {
        serveExpenseForm(fn (): array => [TextInput::make('title'), Select::make('answer')->options(fn (): array => ['10' => 'Ten', '20' => 'Twenty'])->disabled(fn (?Expense $record): bool => $record !== null)]);

        expect(($this->send)(['answer' => '20'])->structured['errors']['answer'] ?? [])->toHaveCount(1);
    });

    it('is an input when only some records disable it, and says so', function (): void {
        serveExpenseForm(fn (): array => [TextInput::make('title'), TextInput::make('answer')->disabled(fn (?Expense $record): bool => $record?->title === 'Taxi')->dehydrated()]);

        expect(described($this->mcpTool('filament_save_expense')->input->get('answer')))->toContain('it can be disabled, depending on the record or the other answers')
            ->and(array_keys(($this->send)(['answer' => '99'])->structured['errors'] ?? []))->toBe(['answer'])
            ->and($this->expense->refresh()->answer)->toBe('10');

        $this->expense->update(['title' => 'Bus']);

        expect(($this->send)(['answer' => '99'])->isError)->toBeFalse()
            ->and($this->expense->refresh()->answer)->toBe('99');
    });

    it('is still filled from the signed-in person, and by the form on a create page', function (): void {
        config()->set('mcp-bridge.security.fill_from_auth', ['title']);
        serveExpenseForm(fn (): array => [TextInput::make('title')->required()->disabled()->dehydrated(), totalField()->required()->default('0'), TextInput::make('receipt')]);
        $agent = expenseAgent();

        $result = $this->callMcpTool('filament_create_expense', ['receipt' => 'r'], $agent);

        expect($result->isError)->toBeFalse($result->text)
            ->and(Expense::query()->latest('id')->first())->title->toBe((string) $agent->id)->answer->toBe('0');
    });

    it('is not named for a form built per record, and is refused there too', function (): void {
        ExpenseResource::$form = fn (): array => [];
        ExpenseResource::$actions = fn (): array => [
            Action::make('adjust')
                ->schema(fn (?Expense $record): array => $record?->title === 'None' ? [] : [TextInput::make('title'), totalField()])
                ->action(fn (array $data, Expense $record) => $record->update($data)),
        ];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['edit:adjust' => ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']]]]);

        expect($this->mcpTool('filament_adjust_expense')->input->get('data')?->description)->toContain('they are: title.')
            ->and(array_keys($this->callMcpTool('filament_adjust_expense', ['id' => $this->expense->id, 'data' => ['answer' => '99']], expenseAgent())->structured['errors'] ?? []))->toBe(['data.answer']);
    });
});

it('tells an agent that a list is replaced whole, where the rest of the form keeps what is not sent', function (): void {
    serveExpenseForm(fn (): array => [
        TextInput::make('title'),
        Repeater::make('lines')->schema([Hidden::make('key'), TextInput::make('name'), Repeater::make('stops')->schema([TextInput::make('city')]), TagsInput::make('tags')]),
        Group::make([TagsInput::make('tags'), KeyValue::make('codes'), TextInput::make('note'), Builder::make('parts')->blocks([Block::make('fare')->schema([TextInput::make('price')])])])->statePath('meta'),
    ]);
    [$save, $create] = array_map(fn (string $tool): InputSchema => $this->mcpTool($tool)->input, ['filament_save_expense', 'filament_create_expense']);
    $list = 'Replaces the whole list: send every item, each with all of its fields and lists, since what is left out is gone.';
    $value = 'Replaces all of it: send everything that is to stay.';

    // Before anything else that is said of it, and not of each list inside.
    expect(described($save->get('lines')))->toStartWith("Lines. {$list}")
        ->and(described($save->get('meta.parts')))->toStartWith("Parts. {$list}")
        ->and(described($save->get('meta.tags')))->toStartWith("Tags. {$value}")
        ->and(described($save->get('meta.codes')))->toStartWith("Codes. {$value}")
        ->and(described($save->get('lines.*.stops')).described($save->get('lines.*.tags')).described($save->get('meta.note')))->not->toContain('Replaces')
        // A new record has nothing to replace.
        ->and(described($create->get('meta.tags')))->not->toContain('Replaces');
});

describe('a file an agent sends', function (): void {
    /** One file, several, one in a group, and two the agent is never sent for. */
    function formOfFiles(): Closure
    {
        $file = fn (string $name): FileUpload => FileUpload::make($name)->disk('receipts');

        return fn (): array => [
            TextInput::make('title'),
            $file('receipt')->acceptedFileTypes(['text/plain', 'application/pdf'])->maxSize(20),
            $file('lines')->multiple()->maxFiles(3),
            Group::make([TextInput::make('note'), $file('photo'), $file('scan')])->statePath('meta'),
            // As the media library's field saves: nothing in the data, everything
            // through the relationship, and each saved file its state has no key of is deleted.
            $file('media')->multiple()->dehydrated(false)
                ->loadStateFromRelationshipsUsing(fn (FileUpload $component) => $component->rawState(['saved-1' => 'm.txt']))
                ->saveRelationshipsUsing(function (FileUpload $component): void {
                    test()->saves = [...test()->saves, array_keys($component->getRawState())];
                }),
        ];
    }

    /** @return list<string> what a run left behind of the files it handed Livewire */
    function livewireFiles(): array
    {
        return FileUploadConfiguration::storage()->allFiles();
    }

    beforeEach(function (): void {
        createUploadsTable();
        Storage::fake('local');
        Storage::fake('receipts');

        foreach (['r.txt', 'a.txt', 'b.txt', 'p.txt', 's.txt'] as $file) {
            Storage::disk('receipts')->put($file, 'saved');
        }

        config()->set('mcp-bridge.sources.filament.files', true);
        serveExpenseForm(formOfFiles(), ['withhold_input' => ['meta.scan', 'media']]);
        $this->saves = [];
        $this->agent = expenseAgent();
        $this->saved = ['title' => 'Taxi', 'receipt' => 'r.txt', 'lines' => ['a.txt', 'b.txt'], 'meta' => ['note' => 'Late', 'photo' => 'p.txt', 'scan' => 's.txt']];
        $this->expense = Expense::query()->create($this->saved);
        $this->upload = fn (string $name = 'new.txt', string $contents = 'new'): string => app(UploadStore::class)->stage($name, base64_encode($contents), $this->agent)->id;
        $this->send = fn (array $answers, string $tool = 'filament_save_expense'): ToolResult => $this->callMcpTool($tool, [...($tool === 'filament_create_expense' ? [] : ['id' => $this->expense->id]), ...$answers], $this->agent);
        $this->held = fn (): array => $this->expense->refresh()->only(array_keys($this->saved));
    });

    afterEach(function (): void {
        if (class_exists(Panel::class)) {
            expect(livewireFiles())->toBe([]);
        }
    });

    it('is asked for only where files are switched on, for the source or for the panel', function (): void {
        $input = $this->mcpTool('filament_save_expense')->input;

        expect($input->get('receipt'))->file->toBe(['file', 'mimetypes:text/plain,application/pdf', 'max:20'])->format->toBe('mcp-upload')->required->toBeFalse()
            ->and(described($input->get('receipt')))->toContain('Receipt.', 'upload_id', 'at most 20 KB', 'takes the place of')
            ->and($input->get('lines')?->type->value)->toBe('array')
            ->and($input->get('lines')?->max)->toBe(3)
            ->and(described($input->get('lines')))->toContain('added to')
            // Livewire's own limit, which the panel's upload meets first.
            ->and($input->get('lines.*')?->file)->toBe(['file', 'max:12288'])
            ->and($input->get('meta.photo')?->file)->not->toBe([])
            ->and($input->get('meta.scan')?->hidden)->toBeTrue();

        $refusal = fn (): string => app(ManifestCompiler::class)->compile()->refusals['filament:'.ExpenseResource::class.':edit:save'][0]->message ?? '';
        config()->set('mcp-bridge.sources.filament.files', false);

        expect($refusal())->toContain('asks for a file in [receipt]', 'sources.filament.files');

        config()->set('mcp-bridge.sources.filament.panel', ['desk' => ['files' => true]]);

        expect($refusal())->toBe('');
    });

    it('is stored as a browser\'s is, on a create and in place of the one a record has', function (string $tool): void {
        $result = ($this->send)(['title' => 'Bus', 'receipt' => ($this->upload)('ticket.txt', 'ticket'), 'meta' => ['photo' => ($this->upload)('photo.txt', 'photo')]], $tool);
        $expense = Expense::query()->latest('id')->first();

        expect($result->isError)->toBeFalse($result->text)
            ->and($expense?->title)->toBe('Bus')
            ->and($expense?->receipt)->not->toBe('r.txt')
            ->and(Storage::disk('receipts')->get((string) $expense?->receipt))->toBe('ticket')
            ->and(Storage::disk('receipts')->get($expense?->meta['photo']))->toBe('photo')
            // The ones it was not sent, and the ones it never is.
            ->and($expense?->lines ?? [])->toBe($tool === 'filament_create_expense' ? [] : ['a.txt', 'b.txt'])
            ->and($expense?->meta['scan'] ?? null)->toBe($tool === 'filament_create_expense' ? null : 's.txt')
            ->and($this->saves)->toBe([]);
    })->with(['filament_create_expense', 'filament_save_expense']);

    it('is added to the ones a field of several has', function (): void {
        $result = ($this->send)(['lines' => [($this->upload)('c.txt', 'third')]]);
        $files = $this->expense->refresh()->lines;

        expect($result->isError)->toBeFalse($result->text)
            ->and(array_slice($files, 0, 2))->toBe(['a.txt', 'b.txt'])
            ->and($files)->toHaveCount(3)
            ->and(Storage::disk('receipts')->get($files[2]))->toBe('third')
            ->and(($this->held)())->toEqual([...$this->saved, 'lines' => $files]);
    });

    it('is left as it is when nothing is sent for it', function (array $nothing): void {
        $result = ($this->send)(['title' => 'Bus', ...$nothing]);

        expect($result->isError)->toBeFalse($result->text)
            ->and(($this->held)())->toEqual([...$this->saved, 'title' => 'Bus']);
    })->with([
        'left out' => [[]],
        'null' => [['receipt' => null, 'lines' => null, 'meta' => ['photo' => null]]],
        'empty' => [['receipt' => '', 'lines' => []]],
    ]);

    it('is held to the form\'s limits and Livewire\'s, and can be sent again', function (Closure $answers, string $path, string $says): void {
        config()->set('livewire.temporary_file_upload.rules', ['required', 'file', 'max:30']);
        $sent = $answers->call($this);
        $files = Storage::disk('receipts')->allFiles();

        $result = ($this->send)(['title' => 'Bus', ...$sent]);

        expect(array_keys($result->structured['errors'] ?? []))->toBe([$path])
            ->and($result->structured['errors'][$path][0])->toContain($says)
            ->and(($this->held)())->toEqual($this->saved)
            ->and(Storage::disk('receipts')->allFiles())->toBe($files)
            ->and(McpUpload::query()->get()->every(fn (McpUpload $upload): bool => Storage::disk('local')->exists($upload->path)))->toBeTrue();
    })->with([
        'another type' => [fn (): array => ['receipt' => ($this->upload)('page.html', '<html><body>x</body></html>')], 'receipt', 'type'],
        'too large for the field' => [fn (): array => ['receipt' => ($this->upload)('long.txt', str_repeat('x', 21 * 1024))], 'receipt', '20'],
        'too large for Livewire' => [fn (): array => ['meta' => ['photo' => ($this->upload)('long.txt', str_repeat('x', 31 * 1024))]], 'meta.photo', '30'],
        'more than the field takes' => [fn (): array => ['lines' => [($this->upload)(), ($this->upload)()]], 'lines', '3'],
    ]);

    it('is never taken as a path, another person\'s upload or an answer to a field nobody fills', function (Closure $answers, string $path): void {
        $result = ($this->send)($answers->call($this));

        expect(array_keys($result->structured['errors'] ?? []))->toBe([$path])
            ->and(($this->held)())->toEqual($this->saved)
            ->and($this->saves)->toBe([]);
    })->with([
        'a path on the disk' => [fn (): array => ['receipt' => 's.txt'], 'receipt'],
        'a path among several' => [fn (): array => ['lines' => ['s.txt']], 'lines.0'],
        'another\'s upload' => [fn (): array => ['receipt' => app(UploadStore::class)->stage('x.txt', base64_encode('x'), expenseAgent())->id], 'receipt'],
        'a withheld one' => [fn (): array => ['meta' => ['scan' => ($this->upload)()]], 'meta.scan'],
        'a withheld one at the top' => [fn (): array => ['media' => ($this->upload)()], 'media'],
    ]);

    it('is refused for a field the form disables or does not show', function (Closure $field, string $says): void {
        serveExpenseForm(fn (): array => [TextInput::make('title'), $field(FileUpload::make('receipt')->disk('receipts'))]);

        expect(($this->send)(['receipt' => ($this->upload)()])->structured['errors']['receipt'][0] ?? '')->toContain($says)
            ->and($this->expense->refresh()->receipt)->toBe('r.txt')
            ->and(($this->send)(['title' => 'Bus', 'receipt' => null])->isError)->toBeFalse();
    })->with([
        'disabled' => [fn (FileUpload $field): FileUpload => $field->disabled(fn (?Expense $record): bool => $record?->title === 'Taxi'), 'disabled'],
        'hidden' => [fn (FileUpload $field): FileUpload => $field->visible(fn (Get $get): bool => $get('title') === 'Bus'), 'does not show'],
    ]);

    it('is saved through its relationship when the field keeps it there, and no other field is', function (): void {
        serveExpenseForm(formOfFiles(), ['withhold_input' => ['meta.scan']]);

        expect(($this->send)(['title' => 'Bus'])->isError)->toBeFalse()
            ->and($this->saves)->toBe([])
            ->and(($this->send)(['media' => [($this->upload)()]])->isError)->toBeFalse()
            ->and($this->saves)->toHaveCount(1)
            ->and($this->saves[0])->toHaveCount(2)->toContain('saved-1')
            ->and(($this->held)())->toEqual([...$this->saved, 'title' => 'Bus']);
    });

    it('is taken by an action\'s form, named in its confirmation, and untouched until it is confirmed', function (): void {
        $entry = ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses'], 'confirm' => true];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['edit:settle' => $entry]]);
        ExpenseResource::$form = fn (): array => [];
        ExpenseResource::$actions = fn (): array => [
            Action::make('settle')
                ->schema([FileUpload::make('receipt')->disk('receipts')->preserveFilenames()->required()])
                ->modalDescription(fn (): string => 'Kept with the expense.')
                ->action(fn (array $data, Expense $record) => $record->update($data)),
        ];
        $answers = ['receipt' => ($this->upload)('signed.txt', 'signed')];
        $asked = ($this->send)($answers, 'filament_settle_expense');

        expect($asked->errorCode)->toBe('MCP_BRIDGE_CONFIRMATION_REQUIRED')
            ->and($asked->structured['confirmation']['files'])->toBe([['input' => 'receipt', 'name' => 'signed.txt', 'size' => 6]])
            ->and(livewireFiles())->toBe([])
            ->and($this->expense->refresh()->receipt)->toBe('r.txt')
            ->and($this->confirmMcpTool('filament_settle_expense', ['id' => $this->expense->id, ...$answers], $this->agent)->isError)->toBeFalse()
            ->and($this->expense->refresh()->receipt)->toBe('signed.txt')
            ->and(Storage::disk('receipts')->get('signed.txt'))->toBe('signed');
    });

    it('is still refused in a list\'s items and in a form built per record', function (): void {
        $refusals = fn (): array => array_map(fn (array $refusals): string => $refusals[0]->message, app(ManifestCompiler::class)->compile()->refusals);
        serveExpenseForm(fn (): array => [Repeater::make('lines')->schema([TextInput::make('name'), FileUpload::make('scan')])]);

        expect($refusals()['filament:'.ExpenseResource::class.':edit:save'] ?? '')->toContain('asks for a file in [lines]');

        ExpenseResource::$form = fn (): array => [];
        ExpenseResource::$actions = fn (): array => [Action::make('settle')->schema(fn (?Expense $record): array => [TextInput::make('title'), FileUpload::make('receipt')])->action(fn () => null)];
        config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['edit:settle' => ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses']]]]);

        expect($refusals()['filament:'.ExpenseResource::class.':edit:settle'] ?? '')->toContain('asks for a file in [receipt]');
    });

    it('is refused once files are switched off, by a manifest from before', function (): void {
        $definition = $this->mcpTool('filament_save_expense');
        config()->set('mcp-bridge.sources.filament.files', false);

        $result = app(ToolRunner::class)->run(new ToolCall($definition, ['id' => $this->expense->id, 'receipt' => ($this->upload)()], $this->agent, 'r1'));

        expect(array_keys($result->structured['errors'] ?? []))->toBe(['receipt'])
            ->and(($this->held)())->toEqual($this->saved);
    });
});
