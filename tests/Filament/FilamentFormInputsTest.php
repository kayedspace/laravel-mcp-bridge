<?php

declare(strict_types=1);

use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Schemas\Components\Component;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rules\Unique;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Schema\JsonSchemaCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Expense;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;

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

function expenseAgent(): PanelUser
{
    $user = PanelUser::query()->create(['name' => 'Agent', 'email' => uniqid('expense').'@example.com', 'password' => 'x', 'is_admin' => true, 'panel_access' => true]);

    return $user->withMcpToken($user->createMcpToken('agent', ['expenses:write'])->accessToken);
}

/** What a client reads of a field: its description, with the limits only words can carry. */
function described(Field $field): string
{
    return (string) (new ReflectionMethod(JsonSchemaCompiler::class, 'description'))->invoke(app(JsonSchemaCompiler::class), $field);
}

beforeEach(function (): void {
    if (! class_exists(Panel::class)) {
        $this->markTestSkipped('filament/filament is not installed');
    }

    Schema::create('users', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->boolean('is_admin')->default(false);
        $table->boolean('panel_access')->default(true);
        $table->timestamps();
    });
    Schema::create('expenses', function (Blueprint $table): void {
        $table->id();
        $table->string('title')->nullable();
        $table->string('answer')->nullable();
        $table->timestamps();
    });

    createTokensTable();
    createAuditTable();

    config()->set('auth.providers.users.model', PanelUser::class);
    config()->set('mcp-bridge.sources.filament.enabled', true);
    config()->set('mcp-bridge.sources.filament.panel', 'desk');
    Gate::define('change-expenses', fn (Authenticatable $user): bool => true);
    app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([ExpenseResource::class]));
    Auth::shouldUse('mcp-bridge');
});

afterEach(function (): void {
    if (! class_exists(Panel::class)) {
        return;
    }

    ExpenseResource::$form = ExpenseResource::$actions = null;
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
