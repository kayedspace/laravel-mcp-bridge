<?php

declare(strict_types=1);

use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Enums\ActionStatus;
use Filament\Facades\Filament;
use Filament\Notifications\NotificationMailbox;
use Filament\Panel;
use Filament\PanelRegistry;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Schema;
use Filament\Tables\Concerns\InteractsWithTable;
use Illuminate\Support\Facades\Auth;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\Order;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\OrderResource\EditOrder;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\PanelUser;
use Livewire\LivewireManager;
use Livewire\Mechanisms\DataStore;

/*
 * What running a Filament action headless takes from Filament and Livewire
 * that neither documents. A failure here means an upgrade moved one of
 * them: every message names the member, and FilamentActionRunner::CONTRACT
 * is where the runner and the reader say they rely on it.
 */

/** @return list<array{string, string}> */
function contractMembers(): array
{
    $members = [];

    foreach (FilamentActionRunner::CONTRACT as $class => $names) {
        foreach ($names as $name) {
            $members["{$class}::{$name}"] = [$class, $name];
        }
    }

    return $members;
}

beforeEach(function (): void {
    if (! class_exists(Panel::class)) {
        $this->markTestSkipped('filament/filament is not installed');
    }
});

it('finds every class the runner lists', function (string $class): void {
    expect(class_exists($class) || trait_exists($class) || enum_exists($class))
        ->toBeTrue("{$class} is gone. FilamentActionRunner::CONTRACT relies on it.");
})->with(array_keys(FilamentActionRunner::CONTRACT));

it('finds every member the runner lists', function (string $class, string $member): void {
    $found = str_starts_with($member, '$')
        ? property_exists($class, substr($member, 1))
        : method_exists($class, $member);

    expect($found)->toBeTrue("{$class}::{$member} is gone. FilamentActionRunner::CONTRACT relies on it.");

    // Properties are read by reflection whatever their visibility; methods
    // are called directly, so all but these must stay public.
    if (! str_starts_with($member, '$') && ! in_array($member, ['getMountedActionSchema', 'hydratePivotRelationForTableRecords', 'applyPivotRecordKeyToTableQuery'], true)) {
        expect((new ReflectionMethod($class, $member))->isPublic())->toBeTrue("{$class}::{$member}() is no longer public, and the runner calls it from outside.");
    }
})->with(contractMembers());

it('finds no member missing, so nothing is refused for that reason', function (): void {
    expect(app(FilamentActionRunner::class)->missing())->toBeNull();
});

it('calls each member with the visibility and parameter names it was written against', function (string $class, string $method, string $visibility, array $parameters): void {
    $reflection = new ReflectionMethod($class, $method);
    $actual = $reflection->isPublic() ? 'public' : ($reflection->isProtected() ? 'protected' : 'private');
    $names = array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $reflection->getParameters());

    expect($actual)->toBe($visibility, "{$class}::{$method}() is now {$actual}; the runner calls it as {$visibility}.")
        ->and(array_slice($names, 0, count($parameters)))
        ->toBe($parameters, "{$class}::{$method}() now takes (".implode(', ', $names).'); the runner passes ('.implode(', ', $parameters).').');
})->with([
    [LivewireManager::class, 'new', 'public', ['name']],
    [DataStore::class, 'get', 'public', ['instance', 'key']],
    [InteractsWithActions::class, 'getAction', 'public', ['actions', 'isMounting']],
    [InteractsWithActions::class, 'getMountedAction', 'public', []],
    // Protected, and reached by reflection with this argument by name.
    [InteractsWithActions::class, 'getMountedActionSchema', 'protected', ['actionNestingIndex', 'mountedAction']],
    [InteractsWithActions::class, 'callMountedAction', 'public', []],
    [InteractsWithActions::class, 'bootedInteractsWithActions', 'public', []],
    [InteractsWithTable::class, 'bootedInteractsWithTable', 'public', []],
    [InteractsWithTable::class, 'getTableRecord', 'public', ['key']],
    // Protected too: what a relationship's table does to its rows and its query.
    [InteractsWithTable::class, 'hydratePivotRelationForTableRecords', 'protected', ['records']],
    [InteractsWithTable::class, 'applyPivotRecordKeyToTableQuery', 'protected', ['query']],
    [InteractsWithSchemas::class, 'updatedInteractsWithSchemas', 'public', ['statePath']],
    [Action::class, 'mount', 'public', ['parameters']],
    [Schema::class, 'fill', 'public', ['state']],
    [Schema::class, 'getFlatFields', 'public', ['withHidden']],
]);

it('dispatches through Livewire\'s trigger() with a name and its parameters', function (): void {
    $names = array_map(
        fn (ReflectionParameter $parameter): string => ($parameter->isVariadic() ? '...' : '').$parameter->getName(),
        (new ReflectionFunction('Livewire\trigger'))->getParameters(),
    );

    expect($names)->toBe(['name', '...params'], 'Livewire\trigger() now takes ('.implode(', ', $names).').');
});

it('keeps mountedActions a public array of entries the runner appends to', function (): void {
    $property = new ReflectionProperty(InteractsWithActions::class, 'mountedActions');

    expect($property->isPublic())->toBeTrue('InteractsWithActions::$mountedActions is no longer public.')
        ->and((string) $property->getType())->toBe('?array', 'InteractsWithActions::$mountedActions is no longer an array.');
});

it('tells success from failure with the two statuses the runner reads', function (): void {
    expect(array_map(fn (ActionStatus $status): string => $status->name, ActionStatus::cases()))
        ->toContain('Success', 'Failure');
});

it('lets a mailbox subclass take every notification through push()', function (): void {
    $parameters = (new ReflectionMethod(NotificationMailbox::class, 'push'))->getParameters();

    expect(array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $parameters))
        ->toBe(['notification'], 'NotificationMailbox::push() changed; the runner overrides it to read notifications.')
        ->and((new ReflectionClass(NotificationMailbox::class))->isFinal())->toBeFalse('NotificationMailbox is now final.');
})->skip(fn (): bool => ! class_exists(NotificationMailbox::class), 'This Filament has no notification mailbox.');

it('resolves an appended entry into the action, with its form under mountedActions.N.data', function (): void {
    app(PanelRegistry::class)->register(Panel::make()->id('desk')->path('desk')->resources([OrderResource::class]));
    Filament::setCurrentPanel('desk');

    // `publish` is authorized through a policy, and from 5.12 Filament will not
    // mount an action the signed-in user may not run, so one who may is signed in.
    Auth::setUser((new PanelUser)->forceFill(['id' => 1, 'is_admin' => true]));

    /** @var EditOrder $page */
    $page = app(LivewireManager::class)->new(EditOrder::class);
    $page->record = new Order;
    $page->bootedInteractsWithActions();

    $page->mountedActions[] = ['name' => 'publish', 'arguments' => [], 'context' => []];
    $action = $page->getMountedAction();

    expect($action)->toBeInstanceOf(Action::class, 'An entry of name, arguments and context no longer mounts an action.')
        ->and($action?->getName())->toBe('publish');

    /** @var Schema $schema */
    $schema = (new ReflectionMethod($page, 'getMountedActionSchema'))->invokeArgs($page, ['mountedAction' => $action]);

    expect($schema)->toBeInstanceOf(Schema::class)
        ->and($schema->getStatePath())->toBe('mountedActions.0.data', 'The action form no longer lives under mountedActions.N.data, which validation errors are stripped of.')
        ->and(array_keys($schema->getValidationRules()))->toContain('mountedActions.0.data.headline');
});
