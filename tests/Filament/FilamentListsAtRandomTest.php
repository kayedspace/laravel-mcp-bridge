<?php

declare(strict_types=1);

use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\TextInput;
use Filament\Panel;
use Filament\Schemas\Components\Utilities\Get;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Expense;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\ExpenseResource;
use Random\Engine\Mt19937;
use Random\Randomizer;

/*
 * Which saved item of a list one that was sent is, is told by rules that meet
 * in more ways than anybody writes down, and a fix for one has broken another
 * before. So a person's changes are made at random to random lists, and sent
 * as an agent that read the record would send them, with what no agent fills
 * or without it. `SEED=100 vendor/bin/pest tests/Filament/FilamentListsAtRandomTest.php`
 * looks further.
 */
beforeEach(function (): void {
    serveExpensesPanel();
    config()->set('mcp-bridge.sources.filament.actions', [ExpenseResource::class => ['edit:save' => ['scopes' => ['expenses:write'], 'abilities' => ['change-expenses'], 'read_form' => true]]]);
});

afterEach(function (): void {
    if (class_exists(Panel::class)) {
        ExpenseResource::$form = null;
    }
});

it('gives each item of a list what is its own, or is refused', function (int $seed): void {
    $random = new Randomizer(new Mt19937($seed));
    $pick = fn (array $of): mixed => $of[$random->getInt(0, count($of) - 1)];
    $is = fn (int $percent): bool => $random->getInt(1, 100) <= $percent;

    // What no agent fills of an item: a Hidden key, one that locks another
    // field, a price the form works out, what the form has no field for, or
    // nothing.
    $kinds = ['line' => $pick($of = ['hidden', 'lock', 'price', 'bare', 'none']), 'stop' => $pick($of)];
    $buttons = $is(20) ? ['add' => false, 'delete' => false, 'move' => false] : ['add' => $is(75), 'delete' => $is(75), 'move' => $is(75)];
    $own = fn (string $kind): array => match ($kind) {
        'hidden' => [Hidden::make('ref')],
        'lock' => [Hidden::make('ref'), TextInput::make('rate')->disabled(fn (Get $get): bool => $get('ref') !== null)->dehydrated()],
        'price' => [TextInput::make('ref')->disabled()->dehydrated()],
        default => [],
    };
    $isLive = $is(50);
    $text = fn (string $name): TextInput => $isLive ? TextInput::make($name)->live()->afterStateUpdated(fn (): null => null) : TextInput::make($name);
    ExpenseResource::$form = fn (): array => [Repeater::make('lines')
        ->addable($buttons['add'])->deletable($buttons['delete'])->reorderable($buttons['move'])
        ->schema([$text('name'), ...$own($kinds['line']), Repeater::make('stops')->schema([$text('name'), ...$own($kinds['stop'])]), Repeater::make('fees')->defaultItems(0)->simple(TextInput::make('name'))])];
    $this->refreshMcpTools();

    $ref = 0;
    $names = 3;
    $make = function (string $kind) use ($random, $is, &$ref, &$names): array {
        $ref++;

        return ['id' => $ref, 'name' => 'n'.$random->getInt(1, $names), 'ref' => $kind === 'none' || $is(25) ? null : "r{$ref}"] + ($kind === 'lock' ? ['rate' => $is(80) ? '1' : '2'] : []);
    };
    $many = fn (int $least, int $most, Closure $of): array => array_map(fn (): array => $of(), range(1, $random->getInt($least, $most)));
    $line = fn (): array => [...$make($kinds['line']), 'stops' => $is(35) ? [] : $many(1, 3, fn (): array => $make($kinds['stop'])), 'fees' => $is(50) ? [] : ['1']];

    // What is kept of an item, or what is sent of it, with its own or without.
    $as = function (array $one, Closure $isWith) use (&$as): array {
        return ['name' => $one['name']]
            + ($one['ref'] !== null && $isWith() ? ['ref' => $one['ref']] : [])
            + (isset($one['rate']) ? ['rate' => $one['rate']] : [])
            + (isset($one['stops']) ? ['stops' => array_map(fn (array $stop): array => $as($stop, $isWith), $one['stops']), 'fees' => $one['fees']] : []);
    };
    $change = function (array $items, bool $isLine, array $buttons) use ($random, $is, $make, &$often): array {
        foreach ($items as $at => $one) {
            $items[$at]['name'] = $is($often ? 90 : 25) ? $random->shuffleBytes('uvwxyz') : $one['name'];
        }

        while ($buttons['delete'] && $items !== [] && $is(35)) {
            array_splice($items, $random->getInt(0, count($items) - 1), 1);
        }

        $items = $buttons['move'] && $is($often ? 70 : 30) ? $random->shuffleArray($items) : $items;

        return $buttons['add'] && $is(30) ? [...$items, [...$make('none'), ...($isLine ? ['stops' => $is(50) ? [] : [$make('none')], 'fees' => $is(50) ? [] : ['1']] : [])]] : $items;
    };
    $refs = fn (array $one): array => array_filter([$one['ref'] ?? null, ...array_column($one['stops'] ?? [], 'ref')]);
    // One that is sent with nothing of its own and reads as another is that other one.
    $reads = fn (array $one, array $other): bool => $one['name'] === $other['name']
        && array_diff(array_column($one['stops'] ?? [], 'name'), array_column($other['stops'] ?? [], 'name')) === [];
    $isOther = fn (array $now, array $was, bool $isAll): bool => array_filter($now, fn (array $one): bool => ! ($isAll && $refs($one) !== [])
        && array_filter($was, fn (array $other): bool => $other['id'] !== $one['id'] && $reads($one, $other)) !== []) !== [];
    // All that is its own is gone from one, and one that says nothing of itself is there.
    $isReplaced = fn (array $now, array $was): bool => array_filter($was, fn (array $one): bool => $refs($one) !== [] && array_intersect($refs($one), array_merge(...array_map($refs, $now))) === []) !== []
        && array_filter($now, fn (array $one): bool => $refs($one) === []) !== [];

    $state = fn (Expense $expense): array => array_map(fn (array $one): array => $as(['ref' => null, 'stops' => [], 'fees' => [], ...$one, ...['stops' => array_map(fn (array $stop): array => ['ref' => null, ...$stop], $one['stops'] ?? [])]], fn (): bool => true), $expense->refresh()->lines);
    $agent = expenseAgent();
    $expense = Expense::query()->create(['title' => 'Taxi', 'lines' => []]);
    $all = ['add' => true, 'delete' => true, 'move' => true];

    for ($round = 0; $round < 12; $round++) {
        // Few names make items that read the same, and many make none.
        $names = $pick([3, 30, 30]);
        $often = $is(40);
        $was = $many(1, 4, $line);
        $now = $change($was, true, $buttons);

        // With no button each is the one in its place, whatever is sent of it.
        $isFixed = ! in_array(true, $buttons, true) && $is(50);

        foreach ($now as $at => $one) {
            $now[$at]['stops'] = ! $isFixed && $is(40) ? $change($one['stops'], false, $all) : $one['stops'];
        }

        $with = $pick([0, 50, 100]);
        $sent = array_map(fn (array $one): array => $as($one, fn (): bool => $is($with)), $now);
        $expense->update(['lines' => $kept = array_map(fn (array $one): array => $as($one, fn (): bool => true), $was)]);

        // What the form is read as goes back as it is, and with each item
        // renamed it keeps its own. What the form has no field for is not
        // told, so an item that has some is refused once it is renamed.
        if ($round % 4 === 0) {
            $told = $this->callMcpTool('filament_save_expense', ['id' => $expense->id, 'read_form' => true], $agent)->structured['data']['form']['lines'] ?? [];
            $back = fn (array $lines): bool => $this->callMcpTool('filament_save_expense', ['id' => $expense->id, 'lines' => $lines], $agent)->isError;
            $renamed = fn (array $lines): array => array_map(fn (array $one): array => [...$one, 'name' => "{$one['name']} too", 'stops' => array_map(fn (array $stop): array => [...$stop, 'name' => "{$stop['name']} too"], $one['stops'])], $lines);
            $say = json_encode(['seed' => $seed, 'round' => $round, 'form' => [$kinds, $buttons], 'was' => $kept, 'told' => $told], JSON_PRETTY_PRINT);

            expect($back($told))->toBeFalse($say)->and($state($expense))->toEqual($kept, $say);

            $isRefused = $back($renamed($told));
            expect($isRefused && ! in_array('bare', $kinds, true))->toBeFalse($say)
                ->and($state($expense))->toEqual($isRefused ? $kept : $renamed($kept), $say);
            $expense->update(['lines' => $kept]);
        }

        $result = $this->callMcpTool('filament_save_expense', ['id' => $expense->id, 'lines' => $sent], $agent);
        $left = $state($expense);
        $say = json_encode(['seed' => $seed, 'round' => $round, 'form' => [$kinds, $buttons], 'was' => $kept, 'sent' => $sent, 'left' => $left, 'why' => $result->isError ? $result->text : null], JSON_PRETTY_PRINT);

        $stops = array_column($was, 'stops', 'id');
        $isMixed = $isOther($now, $was, $with === 100) || array_filter($now, fn (array $one): bool => $isOther($one['stops'], $stops[$one['id']] ?? [], $with === 100)) !== [];
        $isNew = $isReplaced($now, $was) || array_filter($now, fn (array $one): bool => $isReplaced($one['stops'], $stops[$one['id']] ?? [])) !== [];

        if ($result->isError) {
            expect($left)->toEqual($kept, $say)
                ->and(! $isFixed && ($with < 100 || $isMixed || $isNew))->toBeTrue($say);

            continue;
        }

        // Whatever it is taken for, no more is gone than was taken out, and nothing is there twice.
        $has = array_merge(...array_map($refs, $left));
        $gone = array_diff(array_merge(...array_map($refs, $was)), array_merge(...array_map($refs, $now)));
        expect(array_unique($has))->toBe($has, $say)
            ->and(count(array_merge(...array_map($refs, $was))) - count($has))->toBeLessThanOrEqual(count($gone), $say);

        if (! $isMixed) {
            expect($left)->toEqual(array_map(fn (array $one): array => $as($one, fn (): bool => true), $now), $say);
        }
    }
})->with(fn (): array => range($from = (int) (getenv('SEED') ?: 2), $from + (getenv('SEED') ? 7 : 3)));
