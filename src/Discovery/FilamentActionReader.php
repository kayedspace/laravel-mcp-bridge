<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Discovery;

use BackedEnum;
use Closure;
use DateTimeInterface;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\AssociateAction;
use Filament\Actions\AttachAction;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DetachAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\EditAction;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ViewAction;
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
use Filament\Panel;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\CreateRecord\Concerns\HasWizard as CreateWizard;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\EditRecord\Concerns\HasWizard as EditWizard;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\QueryBuilder;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\Rules\Unique;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Data\Wire;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Execution\IdempotencyKeys;
use KayedSpace\McpBridge\Schema\RuleMapper;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use Throwable;
use UnitEnum;

/**
 * What a Filament action asks for, read once when the manifest compiles,
 * with nobody signed in and no record.
 *
 * The page is built but never mounted, because mounting asks the page's own
 * access check about a person. A record page gets a blank record of the
 * resource's model, and a table's record action a blank row, which is all an
 * action's form needs to be built.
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
    protected const DESTRUCTIVE = [
        DeleteAction::class => ToolCandidate::DELETES,
        ForceDeleteAction::class => ToolCandidate::DELETES,
        DetachAction::class => 'Removes the link, not the record.',
        DissociateAction::class => 'Removes the link, not the record.',
    ];

    /**
     * The settings Filament turns into a field's validation rules, beside
     * `isRequired`. Read before Filament is asked for the rules, since its
     * answer no longer says which of them a closure gave.
     */
    protected const LIMITS = [
        'regexPattern', 'inValidationRuleValues', 'enum', 'length', 'maxLength', 'minLength', 'minItems', 'maxItems',
        'minValue', 'maxValue', 'rangePadding', 'step', 'isNumeric', 'isInteger', 'minDate', 'maxDate',
    ];

    /** What a component only says, beside its help text, which Filament keeps apart. */
    protected const WORDS = ['label', 'heading', 'hint', 'hintIcon'];

    /** The state path Filament gives the first mounted action's form. */
    protected const PREFIX = 'mountedActions.0.data.';

    /** Whether a form's file fields are inputs, as `sources.filament.files` says. */
    protected bool $files = false;

    public function __construct(
        protected RuleMapper $rules,
        protected FilamentActionRunner $runner,
    ) {}

    /** This reader for a panel whose agents may send files, or may not. */
    public function takingFiles(bool $takes): static
    {
        $reader = clone $this;
        $reader->files = $takes;

        return $reader;
    }

    /**
     * @param  class-string<resource>  $resource
     *                                            `record` says whether the tool names a record of the resource,
     *                                            `related` names the key of a related record a relation manager's
     *                                            record action takes, or is null, `secrets` names each field
     *                                            that would hand over a secret, with why, and `unfillable` each
     *                                            field `withhold_input` names that a form with no record requires,
     *                                            and `unreadable` says that asking for the form failed.
     * @param  list<string>  $withheld  the fields `withhold_input` keeps out of the input, by path
     * @param  (Closure(list<string>): bool)|null  $searchable  whether a related record may be searched for by these columns, and named by them
     * @return array{problems: list<string>, fields: list<FieldArray>, destructive: bool, consequence: string|null, label: string|null, description: string|null, record: bool, related: array{name: string, type: string}|null, perRecord: bool, secrets: array<string, string>, options: list<string>, unfillable: list<string>, unreadable: bool}
     */
    public function read(string $resource, string $page, string $name, ?string $relation = null, array $withheld = [], ?Closure $searchable = null): array
    {
        $read = ['problems' => [], 'fields' => [], 'destructive' => true, 'consequence' => null, 'label' => null, 'description' => null, 'record' => ! in_array($page, ['index', 'create'], true), 'related' => null, 'perRecord' => false, 'secrets' => [], 'options' => [], 'unfillable' => [], 'unreadable' => false];
        $unsupported = $this->runner->unsupported();

        if ($unsupported !== null) {
            return [...$read, 'problems' => ["{$unsupported}, which running an action relies on"]];
        }

        $class = FilamentActionRunner::pageClass($resource, $page);
        $managed = $class !== null && is_subclass_of($class, ManageRelatedRecords::class);
        $expected = match ($page) {
            'table', 'index' => ListRecords::class,
            'create' => CreateRecord::class,
            default => null,
        };

        if ($class === null || ($expected !== null ? ! is_subclass_of($class, $expected) : ! $managed && ! is_subclass_of($class, EditRecord::class) && ! is_subclass_of($class, ViewRecord::class))) {
            return [...$read, 'problems' => [match ($page) {
                'table' => 'has no index page with a table to take [table] record actions from',
                'index' => 'has no index page to take [index] header actions from',
                'create' => 'has no create page to take [create:create] from',
                default => "has no [{$page}] edit or view page, nor a page that manages related records: an action is taken from the header of the index, edit or view page (`index:<name>`, `edit:<name>`), from the index table's record actions (`table:<name>`), from a relation manager on an edit or view page (`edit:<relationship>:<name>`), from the header or the table of a page that manages related records (`<page>:<name>`, `<page>:table:<name>`), or is a page's own form (`create:create`, `edit:save`)",
            }]];
        }

        if ($managed && $relation !== null && $relation !== 'table') {
            return [...$read, 'problems' => ["names [{$page}:{$relation}:{$name}], but a page that manages related records takes its table's actions as [{$page}:table:{$name}]"]];
        }

        if ($relation !== null && ! $managed && ! in_array($page, ['edit', 'view'], true)) {
            return [...$read, 'problems' => ["lists a relation manager on the [{$page}] page, where Filament shows none: relation managers sit on the edit and view pages"]];
        }

        if ($page === 'create' && $name !== 'create') {
            return [...$read, 'problems' => ["names [create:{$name}], but a create page offers only its own form, as [create:create]"]];
        }

        try {
            return [...$read, ...match (true) {
                $managed => $this->relatedPageAction($resource, $class, $name, $relation !== null, $withheld, $searchable),
                $relation !== null => $this->relationAction($resource, $class, $relation, $name, $withheld, $searchable),
                $page === 'create', $page === 'edit' && $name === 'save' => $this->pageForm($resource, $class, $page, $withheld),
                default => $this->action($resource, $class, $page, $name, $withheld),
            }];
        } catch (Throwable $exception) {
            return [...$read, 'problems' => ['cannot be read without a request: '.$exception->getMessage()], 'unreadable' => true];
        }
    }

    /**
     * Every action the resource's pages offer, as entries, for
     * `expose = all`. Read from the definitions alone: nobody is signed in,
     * so no visibility or authorisation closure is asked here, and a call
     * asks each one again. A page that cannot be read costs its own entries,
     * and says why. A relation manager or a related page whose related
     * resource is excluded offers nothing, as that resource's own pages do not.
     *
     * @param  class-string<resource>  $resource
     * @param  list<string>  $excluded  the resources whose tools are switched off
     * @return array{entries: list<string>, problems: array<string, string>}
     */
    public function offered(string $resource, array $excluded = [], ?Panel $panel = null): array
    {
        $entries = [];
        $problems = [];
        $model = $resource::getModel();
        $pages = ['index', 'create', 'edit', 'view'];

        // And every page that manages a record's related records, by its key.
        foreach (array_keys($resource::getPages()) as $page) {
            $class = FilamentActionRunner::pageClass($resource, $page);

            if (! in_array($page, $pages, true) && $class !== null && is_subclass_of($class, ManageRelatedRecords::class) && ! in_array(FilamentActionRunner::relatedResource($resource, $page, null, $panel), $excluded, true)) {
                $pages[] = $page;
            }
        }

        foreach ($pages as $page) {
            $class = FilamentActionRunner::pageClass($resource, $page);

            if ($class === null) {
                continue;
            }

            try {
                $livewire = $this->runner->unmounted($class);

                if ($livewire instanceof CreateRecord) {
                    $entries[] = 'create:create';

                    continue;
                }

                if ($livewire instanceof ManageRelatedRecords) {
                    $livewire->record = new $model;
                    $livewire->bootedInteractsWithActions();

                    foreach ($this->names($livewire->getCachedHeaderActions()) as $name) {
                        $entries[] = "{$page}:{$name}";
                    }

                    $livewire->bootedInteractsWithTable();

                    foreach ($this->names([...$livewire->getTable()->getHeaderActions(), ...$livewire->getTable()->getRecordActions()]) as $name) {
                        $entries[] = "{$page}:table:{$name}";
                    }

                    continue;
                }

                if ($livewire instanceof EditRecord || $livewire instanceof ViewRecord) {
                    $livewire->record = new $model;
                } elseif (! $livewire instanceof ListRecords) {
                    continue;
                }

                if ($livewire instanceof EditRecord) {
                    $entries[] = 'edit:save';
                }

                $livewire->bootedInteractsWithActions();

                foreach ($this->names($livewire->getCachedHeaderActions()) as $name) {
                    $entries[] = "{$page}:{$name}";
                }

                if ($livewire instanceof ListRecords) {
                    $livewire->bootedInteractsWithTable();

                    foreach ($this->names($livewire->getTable()->getRecordActions()) as $name) {
                        $entries[] = "table:{$name}";
                    }

                    continue;
                }

                foreach (FilamentActionRunner::relationManagers($resource) as $relation => $manager) {
                    if (in_array(FilamentActionRunner::relatedResource($resource, $page, $relation, $panel), $excluded, true)) {
                        continue;
                    }

                    $table = $this->runner->relationComponent($manager, new $model, $class);
                    $table->bootedInteractsWithTable();

                    // A manager is read-only on a view page unless it says
                    // otherwise, and then its table offers no actions.
                    foreach ($this->names([...$table->getTable()->getHeaderActions(), ...$table->getTable()->getRecordActions()]) as $name) {
                        $entries[] = "{$page}:{$relation}:{$name}";
                    }
                }
            } catch (Throwable $exception) {
                $problems[$page] = $exception->getMessage();
            }
        }

        return ['entries' => array_values(array_unique($entries)), 'problems' => $problems];
    }

    /**
     * @param  array<array-key, mixed>  $actions
     * @return list<string>
     */
    protected function names(array $actions): array
    {
        $names = [];

        foreach ($actions as $action) {
            if ($action instanceof ActionGroup) {
                $names = [...$names, ...array_map('strval', array_keys($action->getFlatActions()))];
            } elseif ($action instanceof Action && is_string($action->getName())) {
                $names[] = $action->getName();
            }
        }

        return $names;
    }

    /**
     * A create or edit page's own form, which its Create or Save button
     * submits. Read through the page, so the page's own form() and the
     * fields shown only on one operation resolve as they do there. An edit
     * is partial: every field is optional, since the record fills the rest.
     *
     * @param  class-string<resource>  $resource
     * @param  class-string<Page>  $class
     * @param  list<string>  $withheld
     * @return array{problems: list<string>, fields?: list<FieldArray>, destructive?: bool, consequence?: string|null, label?: string|null, secrets?: array<string, string>, options?: list<string>, unfillable?: list<string>}
     */
    protected function pageForm(string $resource, string $class, string $page, array $withheld = []): array
    {
        $livewire = $this->runner->unmounted($class);
        $traits = is_object($livewire) ? class_uses_recursive($livewire) : [];

        if (in_array(CreateWizard::class, $traits, true) || in_array(EditWizard::class, $traits, true)) {
            return ['problems' => ['its form is a wizard, whose steps are validated one at a time in the browser']];
        }

        if ($livewire instanceof EditRecord) {
            $model = $resource::getModel();
            $livewire->record = new $model;
        }

        $schema = $livewire instanceof CreateRecord || $livewire instanceof EditRecord ? $livewire->getSchema('form') : null;
        $problems = [];

        if ($schema instanceof Schema && $livewire instanceof EditRecord) {
            $this->leaveUnsaid($schema);
            $withheld = [...$withheld, ...$this->actorsLists($schema, 'data.')];
        }

        $fields = $schema instanceof Schema ? $this->fields($schema, $problems, 'data.', withheld: $withheld) : [];
        [$fields, $unfillable] = $this->withholdInput($fields, $withheld, $page === 'create');

        if ($page === 'edit') {
            $fields = array_map(fn (Field $field): Field => $field->with(required: false), $this->replaced($fields));
        }

        [$fields, $reserved] = $this->reserved($fields, $resource);

        return [
            'problems' => [...$problems, ...$reserved],
            'fields' => array_map(fn (Field $field): array => $field->toArray(), $fields),
            'destructive' => false,
            'label' => $page === 'create' ? 'Create' : 'Save',
            'secrets' => $schema instanceof Schema ? $this->asSecrets($this->runner->secrets($schema, 'data.'), $withheld) : [],
            'options' => $this->asked($fields),
            'unfillable' => $unfillable,
        ];
    }

    /**
     * An action of a relation manager on the owner's edit or view page: a
     * header action such as create or attach, which takes the owner's key,
     * or a record action, which also takes the related record's.
     *
     * @param  class-string<resource>  $resource
     * @param  class-string<Page>  $ownerPage
     * @param  list<string>  $withheld
     * @param  (Closure(list<string>): bool)|null  $searchable
     * @return array{problems: list<string>, fields?: list<FieldArray>, destructive?: bool, consequence?: string|null, label?: string|null, description?: string|null, related?: array{name: string, type: string}|null, perRecord?: bool, secrets?: array<string, string>, options?: list<string>, unfillable?: list<string>}
     */
    protected function relationAction(string $resource, string $ownerPage, string $relation, string $name, array $withheld = [], ?Closure $searchable = null): array
    {
        $manager = FilamentActionRunner::relationManagers($resource)[$relation] ?? null;

        if ($manager === null) {
            return ['problems' => ["has no relation manager for [{$relation}]"]];
        }

        $model = $resource::getModel();
        $livewire = $this->runner->relationComponent($manager, new $model, $ownerPage);
        $read = $this->mounted($livewire, $resource, $name, true, header: true, withheld: $withheld, searchable: $searchable);

        if ($read['problems'] !== [] || ($read['header'] ?? false)) {
            unset($read['header']);

            return $read;
        }

        unset($read['header']);

        return $this->withRelated($read, $livewire, $relation);
    }

    /**
     * An action of a page that manages a record's related records: one in
     * the page's header, which acts on the owner, or, with `table`, one in
     * the page's table, as a relation manager's is, a record action taking
     * the related record's key as well.
     *
     * @param  class-string<resource>  $resource
     * @param  class-string<ManageRelatedRecords>  $class
     * @param  list<string>  $withheld
     * @param  (Closure(list<string>): bool)|null  $searchable
     * @return array{problems: list<string>, fields?: list<FieldArray>, destructive?: bool, consequence?: string|null, label?: string|null, description?: string|null, related?: array{name: string, type: string}|null, perRecord?: bool, secrets?: array<string, string>, options?: list<string>, unfillable?: list<string>}
     */
    protected function relatedPageAction(string $resource, string $class, string $name, bool $table, array $withheld = [], ?Closure $searchable = null): array
    {
        $livewire = $this->runner->unmounted($class);

        if (! $livewire instanceof ManageRelatedRecords) {
            return ['problems' => ["[{$class}] is not a page that manages related records"]];
        }

        $model = $resource::getModel();
        $livewire->record = new $model;
        $read = $this->mounted($livewire, $resource, $name, $table, header: $table, withheld: $withheld, searchable: $searchable);

        if ($read['problems'] !== [] || ! $table || ($read['header'] ?? false)) {
            unset($read['header']);

            return $read;
        }

        unset($read['header']);

        return $this->withRelated($read, $livewire, $class::getRelationshipName());
    }

    /**
     * A record action of a relationship's table, which takes the related
     * record's key, named for the relationship.
     *
     * @param  array{problems: list<string>, fields?: list<FieldArray>, destructive?: bool, consequence?: string|null, label?: string|null, description?: string|null, perRecord?: bool, secrets?: array<string, string>, options?: list<string>, unfillable?: list<string>}  $read
     * @return array{problems: list<string>, fields?: list<FieldArray>, destructive?: bool, consequence?: string|null, label?: string|null, description?: string|null, related?: array{name: string, type: string}|null, perRecord?: bool, secrets?: array<string, string>, options?: list<string>, unfillable?: list<string>}
     */
    protected function withRelated(array $read, RelationManager|ManageRelatedRecords $livewire, string $relation): array
    {
        $relationship = $livewire->getRelationship();

        if (! $relationship instanceof Relation) {
            return ['problems' => ["[{$relation}] is not a relationship of the resource's model"]];
        }

        $key = FilamentActionRunner::relatedKeyName($relation, $relationship->getRelated());
        // The key of the link, on a table that lets a record be attached twice.
        $keyed = $relationship instanceof BelongsToMany && $livewire->getTable()->hasPivotRecordKeys() ? $relationship->newPivot() : $relationship->getRelated();
        $read['related'] = ['name' => $key, 'type' => $keyed->getKeyType()];

        foreach ($read['fields'] ?? [] as $index => $field) {
            if (explode('.', $field['path'], 2)[0] !== $key) {
                continue;
            }

            if ($field['hidden'] && $field['filled_from'] === null) {
                unset($read['fields'][$index]);
            } else {
                $read['problems'][] = "its form has a field named [{$key}], which is the name this tool gives the related record's key";
            }
        }

        $read['fields'] = array_values($read['fields'] ?? []);

        return $read;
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
     * @return array{search: list<string>, sorts: list<string>, tabs: list<string>, filters: list<FieldArray>, attributes: array<string, list<string>>, compares: array<string, list<string>>, models: array<string, class-string<Model>>, omitted: array<string, string>}
     */
    public function table(string $resource): array
    {
        $read = ['search' => [], 'sorts' => [], 'tabs' => [], 'filters' => [], 'attributes' => [], 'compares' => ['search' => []], 'models' => [], 'omitted' => []];
        $class = FilamentActionRunner::pageClass($resource, 'table');

        // The doctor and the lint say so once, for the whole source.
        if ($class === null || $this->runner->missing() !== null) {
            return $read;
        }

        $page = $this->runner->unmounted($class);

        if (! $page instanceof ListRecords) {
            return $read;
        }

        $page->bootedInteractsWithTable();

        return $this->readTable($page);
    }

    /**
     * The table of a relationship as an owner's page shows it, built for an
     * owner with nothing set, or why there is none to read.
     *
     * @param  class-string<resource>  $resource
     * @param  string  $relation  the relationship, or `table` for a page that manages related records
     */
    public function relatedTable(string $resource, string $page, string $relation): RelationManager|ManageRelatedRecords|string
    {
        $unsupported = $this->runner->unsupported();

        if ($unsupported !== null) {
            return "{$unsupported}, which reading related records relies on";
        }

        $class = FilamentActionRunner::pageClass($resource, $page);
        $model = $resource::getModel();

        if ($class !== null && is_subclass_of($class, ManageRelatedRecords::class)) {
            if ($relation !== 'table') {
                return "names [{$page}:{$relation}], but a page that manages related records shows one relationship, named [{$page}:table]";
            }

            $livewire = $this->runner->unmounted($class);

            if (! $livewire instanceof ManageRelatedRecords) {
                return "[{$class}] is not a page that manages related records";
            }

            $livewire->record = new $model;
        } elseif ($class !== null && (is_subclass_of($class, EditRecord::class) || is_subclass_of($class, ViewRecord::class))) {
            $manager = FilamentActionRunner::relationManagers($resource)[$relation] ?? null;

            if ($manager === null) {
                return "has no relation manager for [{$relation}]";
            }

            $livewire = $this->runner->relationComponent($manager, new $model, $class);
        } else {
            return "has no [{$page}] edit or view page to show a relation manager (`view:<relationship>`), nor a page of that name that manages related records (`<page>:table`)";
        }

        $livewire->bootedInteractsWithTable();

        return $livewire;
    }

    /**
     * What a table lets a person narrow and order it by, whichever page
     * shows it.
     *
     * @return array{search: list<string>, sorts: list<string>, tabs: list<string>, filters: list<FieldArray>, attributes: array<string, list<string>>, compares: array<string, list<string>>, models: array<string, class-string<Model>>, omitted: array<string, string>}
     */
    public function readTable(ListRecords|RelationManager|ManageRelatedRecords $page): array
    {
        $read = ['search' => [], 'sorts' => [], 'tabs' => [], 'filters' => [], 'attributes' => [], 'compares' => ['search' => []], 'models' => [], 'omitted' => []];
        $table = $page->getTable();

        try {
            foreach ($table->getColumns() as $name => $column) {
                if ($column->isGloballySearchable()) {
                    array_push($read['search'], $name, ...$this->compared($column, $name, 'searchColumns'));
                    array_push($read['compares']['search'], ...$this->compares($column, $name, 'searchColumns', 'searchQuery'));
                }

                // Filament ignores a sort on a column the person has not
                // shown, and a list must never quietly ignore an input.
                if ($column->isSortable() && $column->isToggledHiddenByDefault()) {
                    $read['omitted']["sort.{$name}"] = 'a sort on a column hidden until the person shows it, which Filament does not apply';
                } elseif ($column->isSortable()) {
                    $read['sorts'][] = $name;
                    $read['attributes']["sort.{$name}"] = $this->compared($column, $name, 'sortColumns');
                    $read['compares']["sort.{$name}"] = $this->compares($column, $name, 'sortColumns', 'sortQuery');
                }
            }

            // A closure among the extra columns searches what only it knows,
            // so it is named `*`, which no withheld field can be told apart from.
            $extra = $table->getExtraSearchableColumns();
            $read['search'] = $table->isSearchable()
                ? array_values(array_unique([...$read['search'], ...array_map(fn (mixed $column): string => is_string($column) ? $column : '*', $extra)]))
                : [];
            array_push($read['compares']['search'], ...array_filter($extra, is_string(...)));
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
                $schema = Schema::make($page)->statePath('tableFilters')->model($table->getModel())->components([
                    Group::make()->schema($filter->getFormSchema())->statePath($name),
                ]);
                $fields = $this->fields($schema, $problems, 'tableFilters.');

                if ($filter instanceof SelectFilter) {
                    $read['attributes'][$name] = [$filter->getAttribute()];
                    $known = $this->setting($filter, 'modifyQueryUsing') === null;
                    $read['compares']["filter.{$name}"] = $known ? $read['attributes'][$name] : [];

                    // A relationship's filter answers its key a row at a
                    // time: kept back with the relation or its foreign key.
                    if ($filter->queriesRelationships() && ($relationship = $filter->getRelationshipName()) !== null) {
                        $relation = $filter->getRelationship();

                        if ($relation instanceof Relation) {
                            $read['models'][$name] = $relation->getRelated()::class;
                        }

                        $title = $filter->getRelationshipTitleAttribute();
                        $through = [
                            $relationship,
                            ...(blank($title) ? [] : ["{$relationship}.{$title}"]),
                            ...($relation instanceof BelongsTo ? [$relation->getForeignKeyName()] : []),
                        ];
                        $read['attributes'][$name] = [...$read['attributes'][$name], ...$through];
                        $read['compares']["filter.{$name}"] = $known ? $through : [];
                    }
                }
            } catch (Throwable $exception) {
                $problems = ['cannot be read without a request: '.$exception->getMessage()];
                $fields = [];
            }

            // Nothing to send it, and gone without a word unless said here.
            if ($problems === [] && $fields === []) {
                $problems = ['its form has no field an agent can fill'];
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
     * The columns a sort or a search on one column compares where it was told
     * which, as `sortable(['last_name'])` does: each as it is written, and
     * by the path of the column, since those of `author.name` are the
     * author's.
     *
     * @return list<string>
     */
    protected function compared(Column $column, string $name, string $setting): array
    {
        $told = $this->setting($column, $setting);
        $path = str_contains($name, '.') ? Str::beforeLast($name, '.').'.' : '';
        $compared = [];

        foreach (is_array($told) ? array_filter($told, is_string(...)) : [] as $other) {
            array_push($compared, $other, $path.$other);
        }

        return $compared;
    }

    /**
     * What a sort or a search on one column compares, as paths from the
     * table's model and nothing else: not the column's own name when it was
     * told other columns, and nothing when a closure of the table's decides.
     *
     * @return list<string>
     */
    protected function compares(Column $column, string $name, string $setting, string $query): array
    {
        if ($this->setting($column, $query) !== null) {
            return [];
        }

        $told = $this->setting($column, $setting);
        $path = str_contains($name, '.') ? Str::beforeLast($name, '.').'.' : '';

        return is_array($told)
            ? array_values(array_map(fn (string $other): string => $path.$other, array_filter($told, is_string(...))))
            : [$name];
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
     * A header action of the index, edit or view page, or a record action of
     * the index table.
     *
     * @param  class-string<resource>  $resource
     * @param  class-string<Page>  $class
     * @param  list<string>  $withheld
     * @return array{problems: list<string>, fields?: list<FieldArray>, destructive?: bool, consequence?: string|null, label?: string|null, description?: string|null, perRecord?: bool, secrets?: array<string, string>, options?: list<string>, unfillable?: list<string>}
     */
    protected function action(string $resource, string $class, string $page, string $name, array $withheld = []): array
    {
        // A page of its own per action: a page caches the form of the
        // action it resolved, and a second action read from the same page
        // would be handed the first one's.
        $livewire = $this->runner->unmounted($class);

        if (! $livewire instanceof Page) {
            return ['problems' => ["[{$class}] is not a resource page"]];
        }

        if ($livewire instanceof EditRecord || $livewire instanceof ViewRecord) {
            $model = $resource::getModel();
            $livewire->record = new $model;
        }

        $read = $this->mounted($livewire, $resource, $name, $page === 'table', withheld: $withheld);
        unset($read['header']);

        return $read;
    }

    /**
     * The action as the component resolves it, mounted the way its modal
     * would be and never run, which is what its form needs to be built.
     *
     * @param  class-string<resource>  $resource
     * @param  list<string>  $withheld
     * @param  (Closure(list<string>): bool)|null  $searchable
     * @return array{problems: list<string>, fields?: list<FieldArray>, destructive?: bool, consequence?: string|null, label?: string|null, description?: string|null, perRecord?: bool, header?: bool, secrets?: array<string, string>, options?: list<string>, unfillable?: list<string>}
     */
    protected function mounted(Page|RelationManager $livewire, string $resource, string $name, bool $table, bool $header = false, array $withheld = [], ?Closure $searchable = null): array
    {
        if ($livewire instanceof ListRecords || $livewire instanceof RelationManager || $livewire instanceof ManageRelatedRecords) {
            $livewire->bootedInteractsWithTable();

            if ($table && $livewire->getTable()->getAction($name) === null && $livewire->getTable()->getBulkAction($name) !== null) {
                return ['problems' => ["[{$name}] is a bulk action, which runs on a selection of records an agent cannot make"]];
            }
        }

        $livewire->bootedInteractsWithActions();
        $context = $table ? ['table' => true] : [];
        // A relationship's table's header action, which takes no related record.
        $tableHeader = $header && ($livewire instanceof RelationManager || $livewire instanceof ManageRelatedRecords) && $this->isHeaderAction($livewire, $name);
        // One from the list page's header or a relationship's table's.
        $recordless = ($livewire instanceof ListRecords && ! $table) || $tableHeader;

        // Opened on a row, so its form is built for a blank one, as a record
        // page's is for a blank record.
        if ($table && ! $recordless && $livewire instanceof HasTable) {
            $model = $livewire instanceof RelationManager || $livewire instanceof ManageRelatedRecords ? $livewire->getRelationship()->getModel()::class : $resource::getModel();
            $livewire->getTable()->getAction($name)?->record(new $model);
        }

        $thrown = null;

        // Named as mounted before it is found, as a click does: its form is
        // built on the way, and asks which action it is open for, such as by
        // disabledOn('edit').
        $livewire->mountedActions[] = ['name' => $name, 'arguments' => [], 'context' => $context];

        try {
            $action = $livewire->getAction([['name' => $name, 'context' => $context]]);
        } catch (ActionNotResolvableException $exception) {
            // No such action. Anything else thrown is its form's own failure.
            $action = null;
            $thrown = $exception->getMessage();
        }

        if (! $action instanceof Action) {
            return ['problems' => [match (true) {
                $livewire instanceof RelationManager => "has no [{$name}] action in that relation manager's table",
                $livewire instanceof ManageRelatedRecords && $table => "has no [{$name}] action in that page's table",
                $table => "has no [{$name}] record action in its table",
                default => "has no [{$name}] header action",
            }.'; an action that only opens from inside another action\'s modal, or from a form field, cannot be a tool'.($thrown === null ? '' : ". Filament said: {$thrown}")]];
        }

        $problems = $this->unsupported($action, $resource, $livewire);
        $configured = $this->setting($action, 'schema');
        $perRecord = $configured instanceof Closure && $this->perRecord($configured);
        $fields = [];
        $secrets = [];
        $unfillable = [];

        if ($problems === []) {
            // Built for a blank record: a form built per record still names
            // the fields it usually has, and one that cannot be built that
            // way is refused with what stopped it.
            $schema = (new ReflectionMethod($livewire, 'getMountedActionSchema'))->invokeArgs($livewire, ['mountedAction' => $action]);

            if ($schema instanceof Schema && ! $recordless) {
                $this->leaveUnsaid($schema);
                $withheld = [...$withheld, ...$this->actorsLists($schema, self::PREFIX)];
            }

            $fields = $schema instanceof Schema ? $this->fields($schema, $problems, perRecord: $perRecord, withheld: $withheld) : [];
            $secrets = $schema instanceof Schema ? $this->asSecrets($this->runner->secrets($schema, self::PREFIX), $withheld) : [];

            if ($schema instanceof Schema && $searchable !== null) {
                $fields = $this->withRecordSearch($action, $schema, $fields, $perRecord, $searchable);
            }

            [$fields, $unfillable] = $this->withholdInput($fields, $withheld, $recordless);

            // Opened with the record's own values, as an edit page is, so a
            // call names only what it changes.
            if ($action instanceof EditAction) {
                $fields = array_map(fn (Field $field): Field => $field->with(required: false), $this->replaced($fields));
            }
        }

        // A form built per record takes its answers under `data`.
        $options = array_map(fn (string $path): string => $perRecord ? "data.{$path}" : $path, $this->asked($fields));

        if ($perRecord && $problems === []) {
            $fields = [$this->perRecordField($fields)];
        }

        [$fields, $reserved] = $this->reserved($fields, $resource);

        return [
            'problems' => [...$problems, ...$reserved],
            'fields' => array_map(fn (Field $field): array => $field->toArray(), $fields),
            'destructive' => $this->destructive($action),
            'consequence' => $this->consequence($action),
            'label' => ! $recordless && $this->asksForRecord($this->setting($action, 'label')) ? null : $this->text(fn (): mixed => $action->getLabel()),
            'description' => ! $recordless && $this->asksForRecord($this->setting($action, 'modalDescription')) ? null : $this->text(fn (): mixed => $action->getModalDescription()),
            'perRecord' => $perRecord,
            'header' => $tableHeader,
            'secrets' => $secrets,
            'options' => $options,
            'unfillable' => $unfillable,
        ];
    }

    /**
     * The form with the field an attach or an associate finds its record by
     * marked as one to search, as a person types a name into it. Not where
     * its labels or its search would tell what a withheld field holds, nor
     * where the form has a `search` field of its own, whose name the search
     * would take.
     *
     * @param  list<Field>  $fields
     * @param  Closure(list<string>): bool  $searchable
     * @return list<Field>
     */
    protected function withRecordSearch(Action $action, Schema $schema, array $fields, bool $perRecord, Closure $searchable): array
    {
        if ((! $action instanceof AttachAction && ! $action instanceof AssociateAction)
            || array_filter($schema->getFlatFields(withHidden: true), $this->runner->selectsRecord(...)) === []
            || (! $perRecord && array_filter($fields, fn (Field $field): bool => explode('.', $field->path, 2)[0] === ToolCall::SEARCH) !== [])) {
            return $fields;
        }

        // A title or a select a closure builds shows what only it knows,
        // named `*` as a closure among a table's search columns is.
        $title = $action->hasCustomRecordTitle() || (! $action->hasCustomRecordTitleAttribute() && $action->getTable()?->hasCustomRecordTitle() === true)
            || $this->setting($action, 'modifyRecordSelectUsing') !== null ? '*' : $action->getRecordTitleAttribute();

        if (! $searchable([...array_values($action->getRecordSelectSearchColumns() ?? []), ...($title === null ? [] : [$title])])) {
            return $fields;
        }

        return array_map(fn (Field $field): Field => $field->path === 'recordId'
            ? $field->with(origin: [...$field->origin, 'filament:options', 'filament:search'])
            : $field, $fields);
    }

    /**
     * The lists of a record's form whose items hold a field filled from the
     * signed-in person, by path. Each item keeps whose it is, and a list
     * sent would take the place of them all, so none is asked for.
     *
     * @return list<string>
     */
    protected function actorsLists(Schema $schema, string $prefix): array
    {
        $lists = [];

        foreach ($schema->getFlatFields(withHidden: true) as $component) {
            $path = Str::after((string) $component->getStatePath(), $prefix);

            if (($component instanceof Repeater || $component instanceof Builder) && $this->runner->heldInItems($this->runner->fieldsIn($component, $path), $this->runner->filledFromActor()) !== []) {
                $lists[] = $path;
            }
        }

        return $lists;
    }

    /**
     * The form's fields with those `withhold_input` names hidden: never
     * shown to an agent nor taken from one, so an edit keeps their saved
     * values. With no record to fill them from, a required one is listed,
     * since the form could then never be submitted.
     *
     * @param  list<Field>  $fields
     * @param  list<string>  $withheld
     * @return array{0: list<Field>, 1: list<string>}
     */
    protected function withholdInput(array $fields, array $withheld, bool $recordless): array
    {
        $unfillable = [];
        $withheld = array_map(Field::unstarred(...), $withheld);

        // A list whose items hold a named field is withheld whole: its items
        // carry no key, so a list sent would move the values onto others. A
        // group whose fields are inputs of their own keeps the rest of them.
        foreach ($fields as $field) {
            $path = Field::unstarred($field->path);

            if ($field->type === FieldType::Object && array_filter($fields, fn (Field $one): bool => str_starts_with($one->path, "{$field->path}.")) !== []) {
                continue;
            }

            foreach ($withheld as $name) {
                if (str_starts_with($name, "{$path}.")) {
                    $withheld[] = $path;
                }
            }
        }

        foreach ($fields as $index => $field) {
            if ($this->withholds($withheld, $field->path)) {
                if ($recordless && $field->required) {
                    $unfillable[] = $field->path;
                }

                $fields[$index] = $field->hidden('filament:withhold_input');
            }
        }

        return [$fields, $unfillable];
    }

    /**
     * The secrets the form would ask an agent for, less those it never asks.
     *
     * @param  array<string, string>  $secrets
     * @param  list<string>  $withheld
     * @return array<string, string>
     */
    protected function asSecrets(array $secrets, array $withheld): array
    {
        return array_filter($secrets, fn (string $path): bool => ! $this->withholds($withheld, $path), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether a field is one `withhold_input` names, or inside one: a list's
     * items are named with or without their `*`.
     *
     * @param  list<string>  $withheld
     */
    protected function withholds(array $withheld, string $path): bool
    {
        $path = Field::unstarred($path);

        foreach (array_map(Field::unstarred(...), $withheld) as $name) {
            if ($path === $name || str_starts_with($path, "{$name}.")) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields whose choices the form works out from the answers before
     * them, which options_for can ask for.
     *
     * @param  list<Field>  $fields
     * @return list<string>
     */
    protected function asked(array $fields): array
    {
        $asked = [];

        foreach ($fields as $field) {
            if (! $field->hidden && in_array('filament:options', $field->origin, true)) {
                $asked[] = $field->path;
            }
        }

        return $asked;
    }

    /**
     * A form built per record, or from its own state, takes its answers as
     * one object: its fields can differ from record to record, so they are
     * named here as a blank record shows them, and the form Filament builds
     * for the real record decides which it accepts.
     *
     * @param  list<Field>  $fields
     */
    protected function perRecordField(array $fields): Field
    {
        $fields = array_values(array_filter($fields, fn (Field $field): bool => ! $field->hidden));
        $names = array_values(array_unique(array_map(fn (Field $field): string => explode('.', $field->path, 2)[0], $fields)));
        $asked = $this->asked($fields);
        $clocks = array_filter($fields, fn (Field $field): bool => in_array('filament:clock', $field->origin, true));

        return new Field(
            path: 'data',
            type: FieldType::Object,
            description: 'The form\'s answers, keyed by field. The form is built for the record, so its fields can differ from one record to the next'
                .($names === [] ? '.' : '; for a record with nothing set they are: '.implode(', ', $names).'.')
                .($asked === [] ? '' : ' The choices of '.implode(', ', $asked).' are this record\'s, and can depend on the answers before them: ask for them with '.ToolCall::OPTIONS_FOR.', as data.'.$asked[0].'.')
                .implode('', array_map(fn (Field $field): string => " {$field->path}: {$field->description}", $clocks)),
            wire: new Wire(in: WireIn::Body, name: 'data'),
            origin: [
                'filament:data',
                ...(array_filter($clocks, fn (Field $field): bool => in_array('filament:zone', $field->origin, true)) === [] ? [] : ['filament:zone']),
                ...(array_filter($fields, fn (Field $field): bool => in_array('filament:search', $field->origin, true)) === [] ? [] : ['filament:search']),
            ],
        );
    }

    /** Whether the relationship's table offers the action in its header, where it takes no related record. */
    protected function isHeaderAction(RelationManager|ManageRelatedRecords $livewire, string $name): bool
    {
        foreach ($livewire->getTable()->getHeaderActions() as $action) {
            $names = $action instanceof ActionGroup ? array_keys($action->getFlatActions()) : [$action->getName()];

            if (in_array($name, $names, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The form's fields, and what is wrong with one named as one of the
     * tool's own inputs. One no agent fills, such as a disabled one that
     * shows the parent, asks for nothing, so the name is the tool's alone.
     *
     * @param  list<Field>  $fields
     * @param  class-string<resource>  $resource
     * @return array{0: list<Field>, 1: list<string>}
     */
    protected function reserved(array $fields, string $resource): array
    {
        $key = FilamentExecutor::keyName($resource);
        $parents = array_column(FilamentActionRunner::parents($resource), 'input');
        $problems = [];
        $searching = array_filter($fields, fn (Field $field): bool => in_array('filament:search', $field->origin, true)) !== [];

        foreach ($fields as $index => $field) {
            $top = explode('.', $field->path, 2)[0];

            if (! in_array($top, [$key, ...$parents, 'confirm', IdempotencyKeys::INPUT, ToolCall::OPTIONS_FOR, ...($searching ? [ToolCall::SEARCH] : [])], true)) {
                continue;
            }

            if ($field->hidden && $field->filledFrom === null) {
                unset($fields[$index]);
            } else {
                $problems[] = "its form has a field named [{$top}], which is the name this tool already gives ".match (true) {
                    $top === $key => 'the record key',
                    in_array($top, $parents, true) => 'the key of the record it is nested under',
                    default => 'one of its own inputs',
                };
            }
        }

        return [array_values($fields), $problems];
    }

    /**
     * The shapes no set of arguments can drive.
     *
     * @param  class-string<resource>  $resource
     * @return list<string>
     */
    protected function unsupported(Action $action, string $resource, Page|RelationManager $livewire): array
    {
        $problems = [];

        // Filament never mounts a button that only navigates, so it cannot
        // run: one with a URL, unless it is a modal or keeps its click handler.
        if ($this->setting($action, 'hasModal') !== true && $this->setting($action, 'isLivewireClickHandlerEnabled') !== true
            && ($link = $this->link($action, $resource, $livewire)) !== null) {
            $problems[] = $link;
        } elseif ($action->getActionFunction() === null && $this->setting($action, 'modalSubmitAction') === false) {
            // A view button: a modal that shows the record and submits nothing.
            $problems[] = 'it only shows something and changes nothing; the resource\'s get tool reads the record';
        }

        if ($action->isWizard()) {
            $problems[] = 'its form is a wizard, whose steps are validated one at a time in the browser';
        }

        return $problems;
    }

    /**
     * Where the button goes instead of running: its own URL, or the page
     * the component's getDefaultActionUrl() sends a create, edit or view
     * button to, by the same rule.
     *
     * @param  class-string<resource>  $resource
     */
    protected function link(Action $action, string $resource, Page|RelationManager $livewire): ?string
    {
        if ($this->setting($action, 'url') !== null) {
            return 'it opens a URL rather than running on the server';
        }

        $page = match (true) {
            $action instanceof CreateAction => 'create',
            $action instanceof EditAction && ! $livewire instanceof EditRecord => 'edit',
            $action instanceof ViewAction && ! $livewire instanceof ViewRecord => 'view',
            default => null,
        };
        $related = $livewire instanceof RelationManager || $livewire instanceof ManageRelatedRecords;
        $target = $related ? $livewire::getRelatedResource() : $resource;
        $model = $action->getModel();

        if ($page === null || $target === null || ! $target::hasPage($page) || (filled($model) && $model !== $target::getModel())) {
            return null;
        }

        return match (true) {
            $related => "it opens the [{$page}] page of [{$target}] rather than a modal",
            $page === 'create' => 'it opens the create page rather than a modal; list [create:create] to serve that page\'s form',
            $page === 'edit' => 'it opens the edit page rather than a modal; list [edit:save] to serve that page\'s form',
            default => 'it opens the view page rather than a modal; the resource\'s get tool reads the record',
        };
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
     * @param  list<string>  $withheld  the fields an agent never fills, by path
     * @return list<Field>
     */
    protected function fields(Schema $schema, array &$problems, string $prefix = self::PREFIX, bool $perRecord = false, array $withheld = []): array
    {
        $components = [];

        foreach ($schema->getFlatFields(withHidden: true) as $component) {
            $path = (string) $component->getStatePath();
            $components[str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path] = $component;
        }

        [$read, $undecided] = $this->rules($schema, $components);
        $rules = [];

        foreach ($read as $path => $pathRules) {
            $rules[str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path] = $pathRules;
        }

        $fields = [];
        $groups = [];
        // A rule comparing two fields names the other by its label.
        $mapper = $this->rules->withLabels(array_filter(array_map(
            fn (FormField $component): ?string => $this->text(fn (): mixed => $component->getLabel()),
            $components,
        )), $prefix);

        $kept = array_map(Field::unstarred(...), $withheld);

        foreach ($components as $path => $component) {
            $inside = $this->insideAnother($path, array_keys($components));
            $isFile = $component instanceof BaseFileUpload && ! $inside && ! $perRecord;

            // One an agent never fills is left as the record has it.
            if ($this->runner->holdsFile($component) && ! $this->runner->keptOut($kept, $path) && ! ($isFile && $this->files)) {
                $problems[] = "its form asks for a file in [{$path}], ".($isFile
                    ? 'which an agent sends only where sources.filament.files is on: switch it on, or leave the field out with withhold_input'
                    : 'inside a list or a form built per record, where an agent never sends one: leave it out with withhold_input');

                continue;
            }

            // A field inside another one, a Repeater's item or a Builder's
            // block, is described by its parent.
            if ($component instanceof Hidden || $inside) {
                continue;
            }

            $described = $this->field($path, $component, $rules[$path] ?? [], $perRecord, $mapper);

            if ($isFile) {
                $described = $this->file($described[0], $component);
            }

            $undecidedHere = $undecided[$path] ?? [];

            if ($undecidedHere !== []) {
                $described[0] = $described[0]->with(
                    // Nobody is told of a field an agent never fills, but a
                    // form that may require it is one nobody could submit.
                    required: isset($undecidedHere['required']) && $this->withholds($withheld, $path) && ! $this->conditional($component) ? $this->mayBeRequired($component) : null,
                    unexpressible: array_values(array_unique([...$described[0]->unexpressible, ...array_values($undecidedHere)])),
                );
            }

            if ($component instanceof Repeater && $this->runner->keptOut($kept, $path) && $this->opensUnanswered($component)) {
                $described[0] = $described[0]->with(required: true);
            }

            $fields = [...$fields, ...$this->whenDisabled($described, $this->disabled($component))];

            if (($group = $this->group($component)) !== null) {
                $id = spl_object_id($group);
                $groups[$id] ??= ['label' => $this->text(fn (): mixed => $group->getLabel()), 'paths' => []];
                $groups[$id]['paths'][] = $path;
            }
        }

        // A labelled layout holding fields of one object, as a Fieldset does
        // for `title.ar` and `title.en`, names that object.
        foreach ($groups as $group) {
            $parents = array_unique(array_map(fn (string $path): string => str_contains($path, '.') ? Str::beforeLast($path, '.') : '', $group['paths']));

            if ($group['label'] !== null && count($parents) === 1 && $parents[0] !== '' && ! isset($components[$parents[0]])) {
                $fields[] = new Field(path: $parents[0], type: FieldType::Object, description: rtrim($group['label'], '.').'.', wire: new Wire(in: WireIn::Body, name: $parents[0]), origin: ['filament:form']);
            }
        }

        return $fields;
    }

    /**
     * The form's validation rules as far as they are written down, and what
     * each field leaves to the call. Asked here, with nobody signed in and a
     * blank record, a closure would answer for that record alone, and the
     * schema would hold every other to it. So each one is taken out of the
     * fields, which only this build reads, while Filament is asked for the
     * rules, and Filament asks it again of the real record on every call.
     *
     * @param  array<string, FormField>  $components  by path
     * @return array{0: array<string, array<mixed>>, 1: array<string, array<string, string>>}
     */
    protected function rules(Schema $schema, array $components): array
    {
        $undecided = [];
        $restore = [];
        $unbounded = [];

        foreach ($components as $path => $component) {
            $defaults = (new ReflectionClass($component))->getDefaultProperties();
            $swap = function (string $setting, mixed $value) use ($component, &$restore): void {
                $property = new ReflectionProperty($component, $setting);
                $restore[] = [$property, $component, $property->getValue($component)];
                $property->setValue($component, $value);
            };

            if ($this->undecided($this->setting($component, 'isRequired'))) {
                $undecided[$path]['required'] = 'it can be required, depending on the record or the other answers';
                $swap('isRequired', false);
            }

            // Its choices are asked for with options_for.
            if ($this->undecided($this->setting($component, 'options'))) {
                $swap('options', []);
            }

            foreach (self::LIMITS as $limit) {
                $setting = $this->setting($component, $limit);

                // A date object is most often today, which is the build's.
                if ($setting instanceof DateTimeInterface) {
                    $undecided[$path]['checks'] = 'further checks run when it is sent';
                } elseif ($this->undecided($setting)) {
                    $undecided[$path]['limits'] = 'its limits depend on the record or the other answers';
                } else {
                    continue;
                }

                $swap($limit, $defaults[$limit] ?? null);

                // A slider's own range stands in for the one left out.
                if (is_int($defaults[$limit] ?? null)) {
                    $unbounded[] = $component->getStatePath();
                }
            }

            $rules = $this->setting($component, 'rules');
            $kept = [];

            foreach (is_array($rules) ? $rules : [] as $entry) {
                [$rule, $condition] = is_array($entry) ? array_values($entry) + [null, true] : [$entry, true];

                if (! $this->undecided($rule) && ! $this->undecided($condition)) {
                    $kept[] = $entry;

                    continue;
                }

                $made = $this->undecided($condition) ? null : $this->uniqueness($component, $rule);

                if ($made === null) {
                    $undecided[$path]['checks'] = 'further checks run when it is sent';
                } else {
                    $kept[] = [$made, $condition];
                }
            }

            if ($kept !== $rules) {
                $swap('rules', $kept);
            }
        }

        try {
            $read = $schema->getValidationRules();
        } finally {
            foreach (array_reverse($restore) as [$property, $component, $value]) {
                $property->setValue($component, $value);
            }
        }

        foreach ($unbounded as $path) {
            $read[$path] = array_filter($read[$path] ?? [], fn (mixed $rule): bool => ! is_string($rule) || preg_match('/^(min|max):/', $rule) !== 1);
        }

        return [$read, $undecided];
    }

    /**
     * Whether a setting waits for the call: a closure the application wrote,
     * or one of Filament's own that carries one, as `startsWith(fn () => ...)`
     * leaves behind. One that asks only which page it is on is decided by
     * the page the tool is of, the same for every record.
     */
    protected function undecided(mixed $setting): bool
    {
        if (! $setting instanceof Closure) {
            return false;
        }

        $closure = new ReflectionFunction($setting);

        if (! str_starts_with((string) $closure->getClosureScopeClass()?->getName(), 'Filament\\')) {
            return array_map(fn (ReflectionParameter $parameter): string => $parameter->getName(), $closure->getParameters()) !== ['operation'];
        }

        return array_filter($closure->getClosureUsedVariables(), $this->undecided(...)) !== [];
    }

    /**
     * The unique or exists rule a closure makes, or null for any other. What
     * those two ask of an answer is the same for every record, whichever
     * rows the closure narrows them to, so that much can be said of it.
     */
    protected function uniqueness(FormField $component, mixed $rule): Unique|Exists|null
    {
        try {
            $made = $component->evaluate($rule);
        } catch (Throwable) {
            return null;
        }

        return $made instanceof Unique || $made instanceof Exists ? $made : null;
    }

    /**
     * A file field as the input that takes the upload id of its file, or a
     * list of them, held to what the field asks of a file and what Livewire
     * asks of every upload before it. Only limits that are written down: one
     * a closure sets is said, and Filament checks it on the call.
     *
     * @return non-empty-list<Field>
     */
    protected function file(Field $field, BaseFileUpload $component): array
    {
        $maxSize = $this->setting($component, 'maxSize');
        $most = [$maxSize];
        $rules = ['file'];
        $types = $this->setting($component, 'acceptedFileTypes');
        $types = $types instanceof Arrayable ? $types->toArray() : $types;
        $least = $this->setting($component, 'minSize');

        if (is_array($types) && $types !== []) {
            $rules[] = 'mimetypes:'.implode(',', array_filter($types, is_string(...)));
        }

        foreach (Arr::wrap(FileUploadConfiguration::rules()) as $rule) {
            if (is_string($rule) && str_starts_with($rule, 'max:') && is_numeric(substr($rule, 4))) {
                $most[] = (int) substr($rule, 4);
            } elseif (is_string($rule) && ! in_array($rule, ['required', 'file'], true)) {
                $rules[] = $rule;
            }
        }

        $most = array_filter($most, is_int(...));
        $rules = [...$rules, ...(is_int($least) ? ["min:{$least}"] : []), ...($most === [] ? [] : ['max:'.min($most)])];
        $says = array_filter([$types, $least, $maxSize], fn (mixed $limit): bool => $limit instanceof Closure) === []
            ? []
            : ['its limits depend on the record or the other answers'];
        $file = $this->rules->map($field->path, $rules, WireIn::Body);

        if (! $component->isMultiple()) {
            return [new Field(
                path: $field->path,
                type: FieldType::String,
                required: $field->required,
                description: $field->description,
                format: $file->format,
                wire: $field->wire,
                origin: $field->origin,
                unexpressible: [...$file->unexpressible, ...$says, 'it takes the place of the file that is there'],
                file: $file->file,
            )];
        }

        return [
            $field->with(type: FieldType::Array, unexpressible: ['each file is added to the ones that are there']),
            new Field(
                path: "{$field->path}.*",
                type: FieldType::String,
                format: $file->format,
                wire: new Wire(in: WireIn::Body, name: "{$field->path}.*"),
                origin: ['filament:form'],
                unexpressible: [...$file->unexpressible, ...$says],
                file: $file->file,
            ),
        ];
    }

    /**
     * A field as described, with its items, kept from the agent when the
     * form disables it, since nobody changes it in the panel, whether or
     * not it is saved. Null when that depends on the record, which is said.
     *
     * @param  non-empty-list<Field>  $described
     * @return non-empty-list<Field>
     */
    protected function whenDisabled(array $described, ?bool $disabled): array
    {
        if ($disabled === null) {
            $described[0] = $described[0]->with(unexpressible: [...$described[0]->unexpressible, 'it can be disabled, depending on the record or the other answers']);
        }

        return $disabled === true
            ? array_map(fn (Field $field): Field => $field->hidden('filament:disabled'), $described)
            : $described;
    }

    /**
     * Whether the form disables a field, itself or with a layout around it,
     * or only shows it, for every record: null when a closure decides it for
     * the record or the other answers.
     */
    protected function disabled(FormField $component): ?bool
    {
        try {
            $isReadOnly = $this->setting($component, 'isReadOnly');

            if ($isReadOnly === true) {
                return true;
            }

            for ($node = $component; $node !== null; $node = $node->getContainer()->getParentComponent()) {
                if ($this->undecided($this->setting($node, 'isDisabled')) || $this->undecided($this->setting($node->getContainer(), 'isDisabled'))) {
                    return null;
                }
            }

            return match (true) {
                $component->isDisabled() => true,
                $this->undecided($isReadOnly) => null,
                default => method_exists($component, 'isReadOnly') && $component->isReadOnly(),
            };
        } catch (Throwable) {
            return null;
        }
    }

    /** Whether a field with no record behind it is required, as far as asking tells. */
    protected function mayBeRequired(FormField $component): bool
    {
        try {
            return $component->isRequired();
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Whether a list starts with an item that requires an answer, which on a
     * form with no record nobody gives when the list is withheld. Filament
     * starts one with an empty item unless told otherwise.
     */
    protected function opensUnanswered(Repeater $list): bool
    {
        try {
            $items = $list->getDefaultState();
        } catch (Throwable) {
            return false;
        }

        foreach (is_array($items) ? $items : [] as $item) {
            foreach ($this->runner->children($list) as $field) {
                if ($field instanceof FormField && ! $this->conditional($field) && $this->mayBeRequired($field)
                    && blank(is_array($item) ? ($item[$field->getName()] ?? null) : $item) && $this->setting($field, 'defaultState') === null) {
                    return true;
                }
            }
        }

        return false;
    }

    /** The nearest labelled Fieldset around a field. */
    protected function group(Component $component): ?Fieldset
    {
        try {
            $node = $component->getContainer()->getParentComponent();
        } catch (Throwable) {
            return null;
        }

        while ($node instanceof Component) {
            if ($node instanceof Fieldset && $this->text(fn (): mixed => $node->getLabel()) !== null) {
                return $node;
            }

            try {
                $node = $node->getContainer()->getParentComponent();
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $rules
     * @return non-empty-list<Field>
     */
    protected function field(string $path, FormField $component, array $rules, bool $perRecord = false, ?RuleMapper $mapper = null): array
    {
        $conditional = $this->conditional($component);
        $field = ($mapper ?? $this->rules)->map($path, array_values($rules), WireIn::Body);
        $label = $this->text(fn (): mixed => $component->getLabel());
        // Helper text is a Text in the field's below-content schema; one a
        // closure cannot answer here reads as none.
        $help = $this->text(function () use ($component): mixed {
            $below = $component->getChildSchema(FormField::BELOW_CONTENT_SCHEMA_KEY)?->getComponents(withHidden: true)[0] ?? null;

            return $below instanceof Text ? $below->getContent() : null;
        });
        // Read as set, never worked out: a picker shows a time unless told not to.
        $time = $component instanceof DateTimePicker && ! $component instanceof DatePicker && $this->setting($component, 'hasTime') !== false;
        $clock = $component instanceof DateTimePicker ? $this->clock($component, $time) : null;
        $searches = $this->runner->searchesOptions($component);
        $asks = $searches || $this->runner->worksOutOptions($component, $perRecord);

        $field = $field->with(
            required: $field->required && ! $conditional,
            description: trim(($label === null ? '' : rtrim($label, '.').'.').($help === null ? '' : ' '.(preg_match('/[.!?]$/u', $help) ? $help : "{$help}.")).($conditional ? ' Asked for only under some conditions.' : '').($clock === null ? '' : " {$clock}")) ?: null,
            // Choices worked out when asked can be asked for with options_for.
            origin: [
                'filament:form',
                ...($asks ? ['filament:options'] : []),
                // Found by sending a search for options_for to answer.
                ...($searches ? ['filament:search'] : []),
                ...($clock === null ? [] : ['filament:clock']),
                // A time is read in a zone the call names.
                ...($time ? ['filament:zone'] : []),
            ],
        );

        $options = $this->options($component);
        $multiple = $component instanceof CheckboxList || $component instanceof TagsInput
            || ($component instanceof Select && $this->setting($component, 'isMultiple') === true);

        $field = match (true) {
            $component instanceof Toggle, $component instanceof Checkbox => $field->with(type: FieldType::Boolean),
            $component instanceof DateTimePicker && ! $component instanceof TimePicker => $field->with(format: $time ? 'date-time' : 'date'),
            $component instanceof KeyValue => $field->with(type: FieldType::Object),
            $component instanceof Repeater, $component instanceof Builder, $multiple => $field->with(type: FieldType::Array),
            $options !== [] => $field->with(enum: $options),
            default => $field,
        };

        $members = [];

        // Every item has a type, with its choices when they are written down.
        if ($multiple) {
            $members[] = new Field(
                path: "{$path}.*",
                type: FieldType::String,
                description: $asks ? 'The key of one of the field\'s choices, found with options_for.' : null,
                enum: $options,
                wire: new Wire(in: WireIn::Body, name: "{$path}.*"),
                origin: ['filament:form'],
            );
        }

        if ($component instanceof Repeater || $component instanceof Builder) {
            // Said once, of the list around the others.
            $whole = str_contains($path, '*') ? '' : ' Replaces the whole list: send every item, each with all of its fields and lists, since what is left out is gone.';
            $field = $field->with(description: trim($field->description.$whole) ?: null, unexpressible: [...$field->unexpressible, ...$this->itemNotes($component)]);
        }

        if ($component instanceof Repeater) {
            foreach ($this->itemFields($component) as $name => [$child, $disabled]) {
                if (! $child instanceof Hidden) {
                    $members = [...$members, ...$this->whenDisabled($this->field("{$path}.*.{$name}", $child, [], $perRecord), $disabled)];
                }
            }

            // Its rows carry no key an item could name, so none is replaced.
            if ($this->setting($component, 'relationship') !== null) {
                $field = $field->with(unexpressible: [...$field->unexpressible, 'it makes new records, and is taken only while the record has none saved']);
            }
        }

        return [$field, ...$members];
    }

    /**
     * The fields of a form that opens with the record's values, whose tool
     * says that what is not sent stays. That is so of each field and not of
     * the choices, tags or keys inside one, which are sent all together.
     *
     * @param  list<Field>  $fields
     * @return list<Field>
     */
    protected function replaced(array $fields): array
    {
        $paths = array_map(fn (Field $field): string => $field->path, $fields);
        $isOver = fn (string $path, string $of): bool => array_filter($paths, fn (string $one): bool => str_starts_with($one, "{$path}{$of}")) !== [];

        return array_map(fn (Field $field): Field => ! str_contains($field->path, '*') && $field->file === [] && match ($field->type) {
            FieldType::Array => $isOver($field->path, '.*') && ! $isOver($field->path, '.*.'),
            FieldType::Object => ! $isOver($field->path, '.'),
            default => false,
        } ? $field->with(description: trim("{$field->description} Replaces all of it: send everything that is to stay.")) : $field, $fields);
    }

    /**
     * What an agent has to know of a list to change it. It is replaced whole,
     * and with it what no agent fills, or what a closure can keep from one,
     * which only an item sent as it was read says is its own.
     *
     * @return list<string>
     */
    protected function itemNotes(Repeater|Builder $list): array
    {
        $own = [];

        // Two blocks can have a field of one name.
        foreach ($list instanceof Builder ? $this->runner->children($list) : [$list] as $of) {
            foreach ($of instanceof Component ? $this->itemFields($of) : [] as $name => [$child, $disabled]) {
                // Disabling a field keeps it from being saved, unless it is told to be; only reading it does not.
                if ($child instanceof Hidden || ($disabled !== false && ! in_array($this->setting($child, 'isDehydrated') ?? $this->setting($child, 'isReadOnly'), [null, false], true))) {
                    $own[$name] = $name;
                }
            }
        }

        // One a closure decides is told by the refusal.
        $gone = array_keys(array_filter(
            ['add' => 'isAddable', 'delete' => 'isDeletable', 'move' => 'isReorderable'],
            fn (string $button): bool => $this->setting($list, $button) === false,
        ));

        return [
            ...($gone === [] ? [] : ['nobody can '.Arr::join($gone, ', ', ' or ').' an item']),
            ...($own === [] ? [] : ['its items hold ['.implode(', ', $own).'], which no agent fills: send every item that is there as it was read, with these and your changes'
                .(array_intersect(['add', 'delete'], $gone) === [] ? ', leave them out of a new one, and add an item or take one out in a call of its own' : '')]),
        ];
    }

    /**
     * The fields of a list's item by their path in it, those inside a layout
     * included, and whether each is disabled, by itself or with the layout:
     * null when a closure decides. Read as set, since an item's field belongs
     * to no form yet.
     *
     * @return array<string, array{FormField, bool|null}>
     */
    protected function itemFields(Component $list, string $at = '', ?bool $disabled = false): array
    {
        $fields = [];

        foreach ($this->runner->children($list) as $child) {
            if (! $child instanceof Component) {
                continue;
            }

            $set = [$this->setting($child, 'isDisabled'), $this->setting($child, 'isReadOnly')];
            $isDisabled = $disabled === true || in_array(true, $set, true) ? true : (array_filter($set, fn (mixed $one): bool => $one instanceof Closure) !== [] ? null : $disabled);

            if ($child instanceof FormField) {
                $fields[$at.$child->getName()] = [$child, $isDisabled];

                continue;
            }

            $path = (string) $child->getStatePath(isAbsolute: false);
            $fields += $this->itemFields($child, $path === '' ? $at : "{$at}{$path}.", $isDisabled);
        }

        return $fields;
    }

    /**
     * How a date or time field reads an answer: a date as a date, and a time
     * as a clock time in the zone Filament reads it in, whatever offset
     * comes with it. The zone is named only when the picker fixes it: one
     * worked out per person or per record is not known before the call;
     * the answer names it, and a confirmation of an action does.
     */
    protected function clock(DateTimePicker $component, bool $time): ?string
    {
        try {
            if (! $time) {
                return 'Written as 2027-01-04.';
            }

            // A date and a time are joined by a T, as the input's date-time format has them.
            $example = str_replace(' ', 'T', date($component->getInternalFormat(), (int) mktime(9, 30, 0, 1, 4, 2027)));
            $own = $this->setting($component, 'timezone');
        } catch (Throwable) {
            return null;
        }

        return (is_string($own) ? "A clock time in {$own}" : 'A clock time in the time zone the panel applies for the person and the record, which the answer names')
            .", written as {$example}; an offset sent with it is ignored.";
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
        if ($this->consequence($action) !== null) {
            return true;
        }

        $confirmation = $this->setting($action, 'isConfirmationRequired');
        $color = $this->setting($action, 'color') ?? $this->setting($action, 'defaultColor');

        return $confirmation instanceof Closure
            || $confirmation === true
            || $color instanceof Closure
            || $color === 'danger';
    }

    protected function consequence(Action $action): ?string
    {
        foreach (self::DESTRUCTIVE as $class => $consequence) {
            if ($action instanceof $class) {
                return $consequence;
            }
        }

        return null;
    }

    /**
     * Takes out of a form the words a closure works out from the record,
     * which here is blank: "Remaining 0.00" would be told of every record, and
     * a closure that fails on a blank one would cost the action its tool,
     * since walking a form asks for its help texts, hints and headings. Not
     * for a form with no record of its own, which fails in a browser too, nor
     * for a closure that gives components, as `afterHeader()` takes, since one
     * of them can be a field.
     */
    protected function leaveUnsaid(Schema $schema): void
    {
        foreach ($schema->getComponents(withActions: false, withHidden: true) as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            foreach (self::WORDS as $words) {
                if ($this->unsayable($component, $this->setting($component, $words))) {
                    // Without a label a field takes its name's words, and a tab, which needs one, none.
                    (new ReflectionProperty($component, $words))->setValue($component, $component instanceof FormField && $words === 'label' ? null : '');
                }
            }

            $help = $this->setting($component, 'helperTextSchema');
            $written = $this->setting($component, 'childComponents');

            // Only while the help text is what is written there still.
            if (method_exists($component, 'helperText') && is_array($written) && $help === ($written[FormField::BELOW_CONTENT_SCHEMA_KEY] ?? null) && $this->unsayable($component, $help)) {
                $component->helperText(null);
            }

            foreach ($component->getChildSchemas(withHidden: true) as $child) {
                $this->leaveUnsaid($child);
            }
        }
    }

    /** Whether a closure asks for the record, or fails without one. */
    protected function unsayable(Component $component, mixed $words): bool
    {
        if (! $words instanceof Closure) {
            return false;
        }

        if ($this->asksForRecord($words)) {
            return true;
        }

        try {
            $component->evaluate($words);

            return false;
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * Whether a closure takes the record, or is one of Filament's own around
     * one that does, as `helperText(fn (Order $record) => ...)` leaves behind.
     */
    protected function asksForRecord(mixed $setting): bool
    {
        if (! $setting instanceof Closure) {
            return false;
        }

        $closure = new ReflectionFunction($setting);

        foreach ($closure->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($parameter->getName() === 'record' || ($type instanceof ReflectionNamedType && is_a($type->getName(), Model::class, true))) {
                return true;
            }
        }

        return str_starts_with((string) $closure->getClosureScopeClass()?->getName(), 'Filament\\')
            && array_filter($closure->getClosureUsedVariables(), $this->asksForRecord(...)) !== [];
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
