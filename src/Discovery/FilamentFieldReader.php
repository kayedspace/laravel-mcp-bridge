<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Discovery;

use Closure;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Component as ColumnLayout;
use Filament\Tables\Table;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use ReflectionProperty;
use Throwable;

/**
 * Which of a resource's columns and entries are fields, and which of those a
 * person sees.
 *
 * The two are asked at different times. What could be a field is read once,
 * when the manifest compiles, with nobody signed in. Whether it is shown is
 * asked on every call, as the actor and of the record, because a `hidden()`
 * or `visible()` closure is about a person and a record and neither exists
 * at build time. Both walk the components here, by the same rules, so a call
 * never finds a field under a name the build gave to something else.
 */
class FilamentFieldReader
{
    /** The aggregates a column asks Filament to add to the table's own query, which a tool call never runs. */
    protected const AGGREGATES = [
        'relationshipsToCount',
        'relationshipsToExistenceCheck',
        'relationshipToAvg',
        'relationshipToMax',
        'relationshipToMin',
        'relationshipToSum',
    ];

    public function __construct(
        protected ExceptionHandler $exceptions,
    ) {}

    /**
     * The fields the operation may show: the table's columns for a list, the
     * infolist's entries for one record, and the columns again for a
     * resource with no infolist, which a person in the panel sees in the
     * table row anyway. `asked` names those a closure shows or hides, itself
     * or on the layout around it, and `toggled` the columns the table keeps
     * off until a person shows them.
     *
     * @param  class-string<resource>  $resource
     * @return array{fields: list<string>, asked: list<string>, omitted: array<string, string>, toggled: list<string>}
     */
    public function read(string $resource, string $operation): array
    {
        $page = $this->page($resource);
        $components = $operation === 'get' ? $this->infolist($resource, $page)->getComponents(withHidden: true) : [];

        if ($components !== []) {
            return [...$this->entries($components), 'toggled' => []];
        }

        return $this->readTable($this->table($resource, $page));
    }

    /**
     * What a table may show, read from its columns: a resource's, or that of
     * a relation manager or a page that manages related records.
     *
     * @return array{fields: list<string>, asked: list<string>, omitted: array<string, string>, toggled: list<string>}
     */
    public function readTable(Table $table): array
    {
        $read = ['fields' => [], 'asked' => [], 'omitted' => [], 'toggled' => []];

        // The table flattens a split or a stack into its columns and keeps
        // the layout apart, so a layout's own visibility is read from there.
        $collapsible = $table->getCollapsibleColumnsLayout();
        $blocked = $this->blockedColumns([...$table->getColumnsLayout(), ...($collapsible === null ? [] : [$collapsible])]);

        foreach ($table->getColumns() as $name => $column) {
            $reason = $blocked[$name] ?? $this->unreadable($column);

            if ($reason !== null) {
                $read['omitted'][$name] = $reason;

                continue;
            }

            $read['fields'][] = $name;

            for ($component = $column; $component !== null; $component = $component->getLayout()) {
                if ($this->isAsked($component)) {
                    $read['asked'][] = $name;

                    break;
                }
            }

            // Only said in a description, so a closure, which nobody can be
            // asked about here, is left unsaid. The call asks it.
            if (! $table->hasColumnsLayout() && $this->setting($column, 'isToggledHiddenByDefault') === true && $this->setting($column, 'isToggleable') !== false) {
                $read['toggled'][] = $name;
            }
        }

        return $read;
    }

    /**
     * Those of the fields the panel shows whoever may read the record, with
     * no closure to ask: all that can be said when the page the closures
     * belong to does not open.
     *
     * @param  class-string<resource>  $resource
     * @param  list<string>  $fields
     * @return array<string, true>
     */
    public function shownToAll(string $resource, array $fields): array
    {
        $read = $this->read($resource, 'get');

        return array_fill_keys(array_intersect($fields, array_diff($read['fields'], $read['asked'])), true);
    }

    /**
     * Whether the resource describes its record with an infolist rather than
     * leaving it to the table's row.
     *
     * @param  class-string<resource>  $resource
     */
    public function hasInfolist(string $resource): bool
    {
        return $this->infolist($resource, $this->page($resource))->getComponents(withHidden: true) !== [];
    }

    /**
     * The resource's infolist on a page, for a record when there is one: as
     * the view page sets it up, or as a table's view action does.
     *
     * @param  class-string<resource>  $resource
     */
    public function infolist(string $resource, ListRecords|ViewRecord $page, ?Model $record = null): Schema
    {
        $schema = Schema::make($page);

        if ($record !== null) {
            $schema = ($page instanceof ViewRecord ? $page->defaultInfolist($schema) : $schema->operation('view'))->record($record);
        }

        return $resource::infolist($schema);
    }

    /**
     * The table as the list page builds it: the resource's, then whatever
     * the page itself changes of it.
     *
     * @param  class-string<resource>  $resource
     */
    public function table(string $resource, ListRecords $page): Table
    {
        $table = Table::make($page);
        $resource::configureTable($table);

        return $page->table($table);
    }

    /**
     * The columns the table may show this person. A table without a layout
     * decides that once, for the header and every row, as Filament does; one
     * laid out in splits and stacks has no header and decides it per record.
     *
     * @return list<string>
     */
    public function columns(Table $table): array
    {
        return $this->named($table, fn (Column $column): bool => $this->unreadable($column) === null
            && ($table->hasColumnsLayout() || ! $this->hidden($column)));
    }

    /**
     * Those of the columns the table shows before anyone toggles one. A
     * laid out table has no toggles.
     *
     * @return list<string>
     */
    public function untoggledColumns(Table $table): array
    {
        $shown = $this->columns($table);

        return $table->hasColumnsLayout()
            ? $shown
            : $this->named($table, fn (Column $column): bool => in_array($column->getName(), $shown, true) && ! $column->isToggledHidden());
    }

    /**
     * Those of the named columns this person sees on one record. Asked of
     * every table, though Filament draws a table without a layout from the
     * header's answer alone: a closure that reads the record means the row,
     * and Filament asks it so before it runs or updates a cell.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public function columnsOn(Table $table, Model $record, array $names): array
    {
        return $this->named($table, fn (Column $column): bool => in_array($column->getName(), $names, true)
            && ! $this->hidden((clone $column)->record($record)));
    }

    /**
     * Those of the fields the schema shows this person, each `true`, or one
     * answer per item for a field inside a repeatable entry, whose items are
     * records of their own. The schema carries the record.
     *
     * @param  list<string>  $fields
     * @return array<string, bool|array<array-key, mixed>>
     */
    public function shownEntries(Schema $schema, array $fields): array
    {
        $shown = [];

        if ($fields === [] || $this->hidden($schema)) {
            return $shown;
        }

        foreach ($schema->getComponents(withHidden: true) as $component) {
            if (! $component instanceof Component || $this->blocked($component) !== null || $this->hidden($component)) {
                continue;
            }

            $children = $this->children($component);

            if ($children === null) {
                continue;
            }

            if ($component instanceof Entry && $children === []) {
                $found = in_array($component->getName(), $fields, true) ? [$component->getName() => true] : [];
            } else {
                $found = $this->shownWithin($component, $fields);
            }

            // Two entries may share a name, one for each kind of person, so
            // a field is shown when any of them is.
            foreach ($found as $path => $answer) {
                $shown[$path] = $this->either($shown[$path] ?? false, $answer);
            }
        }

        return array_filter($shown, $this->any(...));
    }

    /**
     * The fields under a layout, or an entry with entries of its own, by
     * their full path.
     *
     * @param  list<string>  $fields
     * @return array<string, bool|array<array-key, mixed>>
     */
    protected function shownWithin(Component $component, array $fields): array
    {
        $prefix = $this->under($component);
        $within = array_values(array_map(
            fn (string $field): string => Str::after($field, $prefix),
            array_filter($fields, fn (string $field): bool => str_starts_with($field, $prefix)),
        ));

        if ($within === []) {
            return [];
        }

        try {
            $items = $component instanceof RepeatableEntry ? array_values($component->getItems()) : null;
            $child = $items === null ? $component->getChildSchema() : null;
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return [];
        }

        if ($items === null) {
            $answers = $child === null ? [] : $this->shownEntries($child, $within);
        } else {
            $items = array_map(fn (Schema $item): array => $this->shownEntries($item, $within), $items);
            $answers = [];

            foreach ($within as $field) {
                $answers[$field] = array_map(fn (array $item): bool|array => $item[$field] ?? false, $items);
            }
        }

        $shown = [];

        foreach ($answers as $field => $answer) {
            $shown[$prefix.$field] = $answer;
        }

        return $shown;
    }

    /**
     * @param  bool|array<array-key, mixed>  $one
     * @param  bool|array<array-key, mixed>  $other
     * @return bool|array<array-key, mixed>
     */
    protected function either(bool|array $one, bool|array $other): bool|array
    {
        return match (true) {
            $one === true || $other === true => true,
            is_array($one) && is_array($other) => array_map(
                fn (mixed $one, mixed $other): bool|array => $this->either(is_array($one) ? $one : $one === true, is_array($other) ? $other : $other === true),
                $one,
                $other,
            ),
            default => is_array($one) ? $one : $other,
        };
    }

    /**
     * Whether an answer shows anything. An entry with no items does: that
     * there are none is what the page shows.
     */
    protected function any(mixed $answer): bool
    {
        return $answer === true || $answer === [] || (is_array($answer) && array_filter($answer, $this->any(...)) !== []);
    }

    /**
     * @param  callable(Column): bool  $keep
     * @return list<string>
     */
    protected function named(Table $table, callable $keep): array
    {
        return array_values(array_map(fn (Column $column): string => $column->getName(), array_filter($table->getColumns(), $keep)));
    }

    /**
     * Filament's own answer, for whoever is signed in and the record the
     * component carries, its layouts included. A closure that fails has not
     * said the field may be shown, so it is not, and the failure is reported
     * rather than costing the fields beside it.
     */
    protected function hidden(Column|Component|Schema $component): bool
    {
        try {
            return $component instanceof Schema ? $component->isDirectlyHidden() : $component->isHidden();
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return true;
        }
    }

    /**
     * The resource's own index page, unmounted, because a table and a
     * schema both need a component to belong to and its closures are never
     * asked anything here. A resource without one gets the base list page.
     *
     * @param  class-string<resource>  $resource
     */
    protected function page(string $resource): ListRecords
    {
        $class = ($resource::getPages()['index'] ?? null)?->getPage();
        $page = is_string($class) && is_subclass_of($class, ListRecords::class) ? new $class : new ListRecords;
        $page->parentRecord = FilamentActionRunner::blankParent($resource);

        return $page;
    }

    /**
     * The columns a table layout component hides with itself, by name.
     *
     * @param  array<mixed>  $components
     * @return array<string, string>
     */
    protected function blockedColumns(array $components, ?string $reason = null): array
    {
        $blocked = [];

        foreach ($components as $component) {
            if ($component instanceof Column) {
                if ($reason !== null) {
                    $blocked[$component->getName()] = $reason;
                }
            } elseif ($component instanceof ColumnGroup) {
                $blocked = [...$blocked, ...$this->blockedColumns($component->getColumns(), $reason)];
            } elseif ($component instanceof ColumnLayout) {
                $blocked = [...$blocked, ...$this->blockedColumns($component->getComponents(), $reason ?? $this->visibility($component))];
            }
        }

        return $blocked;
    }

    /**
     * Entries, walked through the layout around them. A repeatable entry's
     * children are paths under it, and so are those of a layout component
     * that shows a related record; a layout component's visibility applies
     * to everything inside it, and one that reads another state path takes
     * its entries with it, because their names are no longer paths on this
     * record.
     *
     * @param  array<mixed>  $components
     * @return array{fields: list<string>, asked: list<string>, omitted: array<string, string>}
     */
    protected function entries(array $components, string $prefix = '', ?string $blocked = null, bool $asked = false): array
    {
        $read = ['fields' => [], 'asked' => [], 'omitted' => []];

        foreach ($components as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            $reason = $blocked ?? $this->blocked($component);
            $isAsked = $asked || $this->isAsked($component);
            $children = $this->children($component);

            if ($children === null) {
                $heading = $this->setting($component, 'heading');
                $name = $component instanceof Entry ? $component->getName() : class_basename($component).(is_string($heading) ? " \"{$heading}\"" : '');
                $read['omitted'][$prefix.$name] = $reason ?? 'its entries are built for the record or the person, and there is neither when the manifest is built';

                continue;
            }

            if ($component instanceof Entry && $children === []) {
                $path = $prefix.$component->getName();

                if ($reason === null) {
                    $read['fields'][] = $path;
                } else {
                    $read['omitted'][$path] = $reason;
                }

                if ($isAsked) {
                    $read['asked'][] = $path;
                }

                continue;
            }

            $nested = $this->entries(
                $children,
                $prefix.$this->under($component),
                $reason,
                $isAsked,
            );

            $read['fields'] = [...$read['fields'], ...$nested['fields']];
            $read['asked'] = [...$read['asked'], ...$nested['asked']];
            $read['omitted'] = [...$read['omitted'], ...$nested['omitted']];
        }

        return $read;
    }

    /** @return array<mixed>|null null where a closure that needs a record builds them, so there is nothing to read */
    protected function children(Component $component): ?array
    {
        try {
            $children = $component->getDefaultChildComponents();
        } catch (Throwable) {
            return null;
        }

        return $children instanceof Schema ? $children->getComponents(withHidden: true) : $children;
    }

    /** Why an infolist component and what it holds are left out, whoever asks, or null when they are not. */
    protected function blocked(Component $component): ?string
    {
        return $component instanceof Entry
            ? $this->unreadable($component)
            : $this->visibility($component) ?? $this->elsewhere($component);
    }

    /**
     * Why a column or entry is never a field, whoever asks: it is hidden
     * from everyone, it shows an image, or its value is not the attribute it
     * names. Null when it may be one.
     */
    protected function unreadable(object $component): ?string
    {
        // An image's value is a file or its address, which a form's file
        // upload never takes from an agent either.
        if ($component instanceof ImageColumn || $component instanceof ImageEntry) {
            return 'it shows an image, which never reaches an agent';
        }

        $reason = $this->visibility($component);

        if ($reason !== null) {
            return $reason;
        }

        // Columns keep a state callback and entries a constant-state flag.
        // A release with neither is one this cannot vouch for, so the field
        // is left out rather than read by a name it may not mean.
        if (! property_exists($component, 'getStateUsing') && ! property_exists($component, 'hasConstantState')) {
            return 'whether its value is computed cannot be read in this Filament release';
        }

        if ($this->setting($component, 'getStateUsing') !== null || $this->setting($component, 'hasConstantState') === true) {
            return 'its value is computed by a closure';
        }

        foreach (self::AGGREGATES as $aggregate) {
            if ($this->setting($component, $aggregate) !== null) {
                return 'its value is an aggregate the panel adds to its own query';
            }
        }

        return null;
    }

    /**
     * Why a component is shown to nobody a call could ask about, or null
     * when it may be shown. Read from its settings rather than by asking
     * isHidden(), which at build time would evaluate a closure with nobody
     * signed in and store that answer for everyone: a closure is a field
     * here, and is asked on every call.
     */
    protected function visibility(object $component): ?string
    {
        if (! property_exists($component, 'isHidden') || ! property_exists($component, 'isVisible')) {
            return 'its visibility cannot be read in this Filament release';
        }

        // JavaScript the page runs, which nothing here can.
        if ($this->setting($component, 'hiddenJs') !== null || $this->setting($component, 'visibleJs') !== null) {
            return 'its visibility is decided in the browser';
        }

        return $this->setting($component, 'isHidden') === true || $this->setting($component, 'isVisible') === false ? 'it is hidden' : null;
    }

    /** Whether a closure says who sees the component. */
    protected function isAsked(object $component): bool
    {
        return $this->setting($component, 'isHidden') instanceof Closure || $this->setting($component, 'isVisible') instanceof Closure;
    }

    /** The path the names inside a component are under: an entry's own, or the relationship a layout component reads. */
    protected function under(Component $component): string
    {
        $path = $component instanceof Entry ? $component->getName() : $this->setting($component, 'relationship');

        return is_string($path) && $path !== '' ? "{$path}." : '';
    }

    /**
     * A layout component that points its entries at a state path of its own.
     * `relationship()` sets one too, of the relationship's name, and then
     * the entries are paths through it.
     */
    protected function elsewhere(object $component): ?string
    {
        return $this->setting($component, 'statePath') === $this->setting($component, 'relationship')
            ? null
            : 'it sits in a layout component with a state path of its own';
    }

    /**
     * A protected setting on a Filament component. Filament offers getters
     * that evaluate these, and the point is not to evaluate them.
     */
    protected function setting(object $component, string $name): mixed
    {
        return property_exists($component, $name) ? (new ReflectionProperty($component, $name))->getValue($component) : null;
    }
}
