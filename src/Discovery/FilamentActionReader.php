<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Discovery;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field as FormField;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Filters\QueryBuilder;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\Wire;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Execution\IdempotencyKeys;
use KayedSpace\McpBridge\Schema\RuleMapper;
use Livewire\LivewireManager;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use Throwable;
use UnitEnum;

/**
 * What a Filament action asks for, read once when the manifest compiles,
 * with nobody signed in and no record.
 *
 * The page is built but never mounted, because mounting asks the page's own
 * access check about a person. A record page gets a blank record of the
 * resource's model, which is all an action's form needs to be built.
 *
 * What is read is a best effort, and safe to be one: Filament validates the
 * real form again when the action runs, so a field described loosely here
 * costs the agent a validation error, never a bypass. What cannot work from
 * an agent's arguments at all is refused, with the reason, rather than
 * exposed to fail on its first call.
 *
 * @phpstan-import-type FieldArray from Field
 */
class FilamentActionReader
{
    /** The prebuilt actions that remove a record or its link, whatever colour they are painted. */
    protected const DESTRUCTIVE = [DeleteAction::class, ForceDeleteAction::class, DetachAction::class, DissociateAction::class];

    /** The state path Filament gives the first mounted action's form. */
    protected const PREFIX = 'mountedActions.0.data.';

    public function __construct(
        protected LivewireManager $livewire,
        protected RuleMapper $rules,
        protected FilamentActionRunner $runner,
    ) {}

    /**
     * @param  class-string<resource>  $resource
     * @return array{problems: list<string>, fields: list<FieldArray>, destructive: bool, label: string|null, description: string|null}
     */
    public function read(string $resource, string $page, string $name): array
    {
        $read = ['problems' => [], 'fields' => [], 'destructive' => true, 'label' => null, 'description' => null];
        $missing = $this->runner->missing();

        if ($missing !== null) {
            return [...$read, 'problems' => [FilamentActionRunner::versions()." lacks [{$missing}], which running an action relies on"]];
        }

        // A nested resource's pages find their record under a parent record
        // the URL names, and a tool call names none.
        if ($resource::getParentResourceRegistration() !== null) {
            return [...$read, 'problems' => ['is nested under another resource, whose record a tool call cannot name']];
        }

        $class = FilamentActionRunner::pageClass($resource, $page);
        $table = $page === 'table';

        if ($class === null || ($table ? ! is_subclass_of($class, ListRecords::class) : ! is_subclass_of($class, EditRecord::class) && ! is_subclass_of($class, ViewRecord::class))) {
            return [...$read, 'problems' => [$table
                ? 'has no index page with a table to take [table] record actions from'
                : "has no [{$page}] edit or view page: an action is taken from the header of an edit or view page, or from the index table's record actions (`table:<name>`)"]];
        }

        try {
            return [...$read, ...$this->action($resource, $class, $table, $name)];
        } catch (Throwable $exception) {
            return [...$read, 'problems' => ['cannot be read without a request: '.$exception->getMessage()]];
        }
    }

    /**
     * What the list page's table lets a person narrow and order it by: the
     * columns its search box searches, its sortable columns, its tabs and
     * its filters' forms. Read from the page unmounted, as an action is, so
     * nobody is asked about; whether this person may use a filter, a column
     * or a tab is asked again on every call, where the answer is theirs.
     *
     * Each part is read on its own, so a tab badge or a filter that needs a
     * request costs that input, never the list.
     *
     * @param  class-string<resource>  $resource
     * @return array{search: list<string>, sorts: list<string>, tabs: list<string>, filters: list<FieldArray>, attributes: array<string, string>, omitted: array<string, string>}
     */
    public function table(string $resource): array
    {
        $read = ['search' => [], 'sorts' => [], 'tabs' => [], 'filters' => [], 'attributes' => [], 'omitted' => []];
        $class = FilamentActionRunner::pageClass($resource, 'table');

        if ($class === null || $this->runner->missing() !== null) {
            return $read;
        }

        $page = $this->livewire->new($class);

        if (! $page instanceof ListRecords) {
            return $read;
        }

        $page->bootedInteractsWithTable();
        $table = $page->getTable();

        try {
            foreach ($table->getColumns() as $name => $column) {
                if ($column->isGloballySearchable()) {
                    $read['search'][] = $name;
                }

                // Filament ignores a sort on a column the person has not
                // shown, and a list must never quietly ignore an input.
                if ($column->isSortable() && $column->isToggledHiddenByDefault()) {
                    $read['omitted']["sort.{$name}"] = 'a sort on a column hidden until the person shows it, which Filament does not apply';
                } elseif ($column->isSortable()) {
                    $read['sorts'][] = $name;
                }
            }

            // A closure among the extra columns searches what only it knows,
            // so it is named `*`, which no withheld field can be told apart from.
            $read['search'] = $table->isSearchable()
                ? array_values(array_unique([...$read['search'], ...array_map(
                    fn (mixed $column): string => is_string($column) ? $column : '*',
                    $table->getExtraSearchableColumns(),
                )]))
                : [];
        } catch (Throwable $exception) {
            [$read['search'], $read['sorts']] = [[], []];
            $read['omitted']['sort'] = 'the columns cannot be read without a request: '.$exception->getMessage();
        }

        try {
            $read['tabs'] = array_map(strval(...), array_keys($page->getCachedTabs()));
        } catch (Throwable $exception) {
            $read['omitted']['tab'] = 'the tabs cannot be read without a request: '.$exception->getMessage();
        }

        foreach ($table->getFilters(withHidden: true) as $name => $filter) {
            if ($filter instanceof QueryBuilder) {
                $read['omitted']["filter.{$name}"] = 'a query builder filter, whose nested constraints no input can describe';

                continue;
            }

            $problems = [];

            try {
                $schema = Schema::make($page)->statePath('tableFilters')->components([
                    Group::make()->schema($filter->getFormSchema())->statePath($name),
                ]);
                $fields = $this->fields($schema, $problems, 'tableFilters.');

                if ($filter instanceof SelectFilter) {
                    $read['attributes'][$name] = $filter->getAttribute();
                }
            } catch (Throwable $exception) {
                $problems = ['cannot be read without a request: '.$exception->getMessage()];
                $fields = [];
            }

            if ($problems !== []) {
                $read['omitted']["filter.{$name}"] = implode('; ', $problems);

                continue;
            }

            $tops = array_values(array_filter($fields, fn (Field $field): bool => ! str_contains($field->path, '*')));

            foreach ($fields as $field) {
                $read['filters'][] = $this->filterField($filter, $name, $field, count($tops) === 1 ? $tops[0]->path : null)->toArray();
            }
        }

        return $read;
    }

    /**
     * One field of a filter's form as a list input under `filter`. A filter
     * with one field takes its value directly, `filter.status`, the way a
     * person thinks of it; one with several takes each by name. The wire
     * carries the field's place in Filament's filter state.
     *
     * @param  string|null  $only  the filter's one field, when it has only one
     */
    protected function filterField(object $filter, string $name, Field $field, ?string $only): Field
    {
        $path = $only === null ? "filter.{$field->path}" : "filter.{$name}".substr($field->path, strlen($only));
        $member = str_contains($field->path, '*');
        // Nullable, because null is how a person clears a filter's default.
        $field = $field->with(required: false, nullable: true, wire: new Wire(in: WireIn::Body, name: $field->path), origin: ['filament:filter']);

        $field = match (true) {
            // Asked true or false; blank leaves the filter off.
            $filter instanceof TernaryFilter && ! $member => $field->with(type: FieldType::Boolean, enum: []),
            // A select filter's options live on the filter, written down or
            // as an enum, and only those are read, never a closure's or a
            // relationship's.
            $filter instanceof SelectFilter && ! $filter instanceof TernaryFilter && ($member || $field->type !== FieldType::Array) && ! $filter->queriesRelationships() => $field->with(enum: $this->filterOptions($filter)),
            default => $field,
        };

        return Field::fromArray([...$field->toArray(), 'path' => $path]);
    }

    /** @return list<string> */
    protected function filterOptions(SelectFilter $filter): array
    {
        $options = $this->setting($filter, 'options');

        if (is_string($options) && enum_exists($options)) {
            return array_map(fn (UnitEnum $case): string => $case instanceof BackedEnum ? (string) $case->value : $case->name, $options::cases());
        }

        return is_array($options) ? array_map(strval(...), array_keys($options)) : [];
    }

    /**
     * @param  class-string<resource>  $resource
     * @param  class-string<Page>  $class
     * @return array{problems: list<string>, fields?: list<FieldArray>, destructive?: bool, label?: string|null, description?: string|null}
     */
    protected function action(string $resource, string $class, bool $table, string $name): array
    {
        // A page of its own per action: a page caches the form of the
        // action it resolved, and a second action read from the same page
        // would be handed the first one's.
        $page = $this->livewire->new($class);

        if (! $page instanceof Page) {
            return ['problems' => ["[{$class}] is not a resource page"]];
        }

        if ($page instanceof ListRecords) {
            $page->bootedInteractsWithTable();

            if ($page->getTable()->getAction($name) === null && $page->getTable()->getBulkAction($name) !== null) {
                return ['problems' => ["[{$name}] is a bulk action, which runs on a selection of records an agent cannot make"]];
            }
        } elseif ($page instanceof EditRecord || $page instanceof ViewRecord) {
            $model = $resource::getModel();
            $page->record = new $model;
        }

        $page->bootedInteractsWithActions();
        $context = $table ? ['table' => true] : [];

        try {
            $action = $page->getAction([['name' => $name, 'context' => $context]]);
        } catch (Throwable) {
            $action = null;
        }

        if (! $action instanceof Action) {
            return ['problems' => [$table
                ? "has no [{$name}] record action in its table; an action that only opens from inside another action's modal, or from a form field, cannot be a tool"
                : "has no [{$name}] header action; an action that only opens from inside another action's modal, or from a form field, cannot be a tool"]];
        }

        $page->mountedActions[] = ['name' => $name, 'arguments' => [], 'context' => $context];
        $schema = (new ReflectionMethod($page, 'getMountedActionSchema'))->invokeArgs($page, ['mountedAction' => $action]);

        $problems = $this->unsupported($action);
        $fields = $schema instanceof Schema && $problems === [] ? $this->fields($schema, $problems) : [];
        $key = FilamentExecutor::keyName($resource);

        foreach ($fields as $field) {
            $top = explode('.', $field->path, 2)[0];

            if (in_array($top, [$key, 'confirm', IdempotencyKeys::INPUT], true)) {
                $problems[] = "its form has a field named [{$top}], which is the name this tool already gives ".($top === $key ? 'the record key' : 'one of its own inputs');
            }
        }

        return [
            'problems' => $problems,
            'fields' => array_map(fn (Field $field): array => $field->toArray(), $fields),
            'destructive' => $this->destructive($action),
            'label' => $this->text(fn (): mixed => $action->getLabel()),
            'description' => $this->text(fn (): mixed => $action->getModalDescription()),
        ];
    }

    /**
     * The shapes no set of arguments can drive.
     *
     * @return list<string>
     */
    protected function unsupported(Action $action): array
    {
        $problems = [];

        if ($this->setting($action, 'url') !== null) {
            $problems[] = 'it opens a URL rather than running on the server';
        }

        if ($action->isWizard()) {
            $problems[] = 'its form is a wizard, whose steps are validated one at a time in the browser';
        }

        $footer = $this->setting($action, 'extraModalFooterActions');

        if ($footer instanceof Closure || (is_array($footer) && $footer !== [])) {
            $problems[] = 'its modal offers further actions, which an agent cannot reach';
        }

        $schema = $this->setting($action, 'schema');

        if ($schema instanceof Closure && $this->perRecord($schema)) {
            $problems[] = 'its form is built per record or from the form\'s own state, so it cannot be described before a record is chosen';
        }

        return $problems;
    }

    /** A form closure asking for the record, its data or the form's own state. */
    protected function perRecord(Closure $schema): bool
    {
        foreach ((new ReflectionFunction($schema))->getParameters() as $parameter) {
            $type = $parameter->getType();
            $named = $type instanceof ReflectionNamedType ? $type->getName() : null;

            if (in_array($parameter->getName(), ['record', 'get', 'data', 'arguments'], true)
                || ($named !== null && (is_a($named, Model::class, true) || is_a($named, Get::class, true)))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The form's fields, as the input schema's fields. The field list comes
     * from the components, hidden ones included, rather than from the rules:
     * a field shown only for some answers has no rules on the empty form, and
     * left out it would be refused as an unknown argument when the agent
     * sends it.
     *
     * @param  list<string>  $problems
     * @return list<Field>
     */
    protected function fields(Schema $schema, array &$problems, string $prefix = self::PREFIX): array
    {
        $rules = [];

        foreach ($schema->getValidationRules() as $path => $pathRules) {
            $rules[str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path] = $pathRules;
        }

        $components = [];

        foreach ($schema->getFlatFields(withHidden: true) as $component) {
            $path = (string) $component->getStatePath();
            $components[str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path] = $component;
        }

        $fields = [];

        foreach ($components as $path => $component) {
            if ($this->upload($component)) {
                $problems[] = "its form asks for a file in [{$path}], and a file reaches a Filament form only through a browser upload";

                continue;
            }

            // A field inside another one, a Repeater's item or a Builder's
            // block, is described by its parent.
            if ($component instanceof Hidden || $this->insideAnother($path, array_keys($components))) {
                continue;
            }

            $fields = [...$fields, ...$this->field($path, $component, $rules[$path] ?? [])];
        }

        return $fields;
    }

    /**
     * @param  array<mixed>  $rules
     * @return list<Field>
     */
    protected function field(string $path, FormField $component, array $rules): array
    {
        $conditional = $this->conditional($component);
        $field = $this->rules->map($path, array_values($rules), WireIn::Body);
        $label = $this->text(fn (): mixed => $component->getLabel());

        $field = $field->with(
            required: $field->required && ! $conditional,
            description: trim(($label === null ? '' : rtrim($label, '.').'.').($conditional ? ' Asked for only under some conditions.' : '')) ?: null,
            origin: ['filament:form'],
        );

        $options = $this->options($component);
        $multiple = $component instanceof CheckboxList || $component instanceof TagsInput
            || ($component instanceof Select && $this->setting($component, 'isMultiple') === true);

        $field = match (true) {
            $component instanceof Toggle, $component instanceof Checkbox => $field->with(type: FieldType::Boolean),
            $component instanceof DatePicker => $field->with(format: 'date'),
            $component instanceof DateTimePicker && ! $component instanceof TimePicker => $field->with(format: 'date-time'),
            $component instanceof KeyValue => $field->with(type: FieldType::Object),
            $component instanceof Repeater, $component instanceof Builder, $multiple => $field->with(type: FieldType::Array),
            $options !== [] => $field->with(enum: $options),
            default => $field,
        };

        $members = [];

        if ($multiple && $options !== []) {
            $members[] = new Field(path: "{$path}.*", type: FieldType::String, enum: $options, wire: new Wire(in: WireIn::Body, name: "{$path}.*"), origin: ['filament:form']);
        }

        if ($component instanceof Repeater) {
            foreach ($this->children($component) as $child) {
                if ($child instanceof FormField && ! $child instanceof Hidden) {
                    $members = [...$members, ...$this->field("{$path}.*.{$child->getName()}", $child, [])];
                }
            }
        }

        return [$field, ...$members];
    }

    /**
     * Whether the field, or a layout component around it, is shown by a
     * closure: required on the empty form says nothing about the form the
     * agent's answers produce.
     */
    protected function conditional(Component $component): bool
    {
        $node = $component;

        while ($node instanceof Component) {
            foreach (['isHidden', 'isVisible'] as $setting) {
                if ($this->setting($node, $setting) instanceof Closure) {
                    return true;
                }
            }

            try {
                $node = $node->getContainer()->getParentComponent();
            } catch (Throwable) {
                // A Repeater's item field, read from its definition, belongs
                // to no form yet.
                $node = null;
            }
        }

        return false;
    }

    /**
     * The choices a field offers when they are written down, never when a
     * closure or a relationship works them out: that would be read with
     * nobody signed in, and a relationship's would put rows of the database
     * in the manifest.
     *
     * @return list<string>
     */
    protected function options(FormField $component): array
    {
        if (! $component instanceof Select && ! $component instanceof Radio && ! $component instanceof CheckboxList && ! $component instanceof ToggleButtons) {
            return [];
        }

        if ($this->setting($component, 'relationship') !== null) {
            return [];
        }

        $options = $this->setting($component, 'options');

        if (is_string($options) && enum_exists($options)) {
            return array_map(
                fn (UnitEnum $case): string => $case instanceof BackedEnum ? (string) $case->value : $case->name,
                $options::cases(),
            );
        }

        if (! is_array($options)) {
            return [];
        }

        $keys = [];

        // A grouped list nests its options one level down.
        foreach ($options as $key => $label) {
            foreach (is_array($label) ? array_keys($label) : [$key] as $option) {
                $keys[] = (string) $option;
            }
        }

        return $keys;
    }

    /** A file field anywhere under this one, including in a Repeater's item, which has no item yet to show it. */
    protected function upload(Component $component): bool
    {
        if ($component instanceof BaseFileUpload) {
            return true;
        }

        foreach ($this->children($component) as $child) {
            if ($child instanceof Component && $this->upload($child)) {
                return true;
            }
        }

        return false;
    }

    /** @return array<mixed> */
    protected function children(Component $component): array
    {
        try {
            $children = $component->getDefaultChildComponents();
        } catch (Throwable) {
            return [];
        }

        return $children instanceof Schema ? $children->getComponents(withHidden: true) : $children;
    }

    /** @param list<string> $paths */
    protected function insideAnother(string $path, array $paths): bool
    {
        foreach ($paths as $other) {
            if ($other !== $path && str_starts_with($path, $other.'.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Destructive unless it can be shown not to be. Filament's own
     * confirmation never reaches the server, so the package's confirmation
     * handle, which this decides, is the only one an agent meets.
     *
     * The settings are read as they were given, never evaluated: a closure
     * asked here would answer for a blank record and nobody signed in, and
     * `requiresConfirmation(fn (Order $record) => $record->total > 100)`
     * would compile as never asking. A closure counts as one that says yes.
     */
    protected function destructive(Action $action): bool
    {
        foreach (self::DESTRUCTIVE as $class) {
            if ($action instanceof $class) {
                return true;
            }
        }

        $confirmation = $this->setting($action, 'isConfirmationRequired');
        $color = $this->setting($action, 'color') ?? $this->setting($action, 'defaultColor');

        return $confirmation instanceof Closure
            || $confirmation === true
            || $color instanceof Closure
            || $color === 'danger';
    }

    /** A label or description as plain text, or null when it cannot be read without a request. */
    protected function text(Closure $read): ?string
    {
        try {
            $value = $read();
        } catch (Throwable) {
            return null;
        }

        $text = is_string($value) || $value instanceof Htmlable ? trim(strip_tags($value instanceof Htmlable ? $value->toHtml() : $value)) : '';

        return $text === '' ? null : $text;
    }

    /**
     * A protected setting on a Filament object. Its getter would evaluate
     * it, and the point is not to.
     */
    protected function setting(object $object, string $name): mixed
    {
        return property_exists($object, $name) ? (new ReflectionProperty($object, $name))->getValue($object) : null;
    }
}
