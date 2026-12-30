<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use BackedEnum;
use Closure;
use Composer\InstalledVersions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Enums\ActionStatus;
use Filament\Actions\Events\ActionCalled;
use Filament\Actions\Exceptions\ActionNotResolvableException;
use Filament\Facades\Filament;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Builder as BlockList;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Concerns\CanBeLengthConstrained;
use Filament\Forms\Components\Concerns\CanBeValidated;
use Filament\Forms\Components\Concerns\CanLimitItemsCount;
use Filament\Forms\Components\Concerns\HasEnum;
use Filament\Forms\Components\Concerns\HasOptions;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field as FormField;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Slider;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Notifications\NotificationMailbox;
use Filament\Pages\Concerns\InteractsWithHeaderActions;
use Filament\Panel;
use Filament\Resources\Concerns\InteractsWithRelationshipTable;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Pages\Concerns\HasRelationManagers;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\RelationManagers\RelationManagerConfiguration;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Concerns\HasLabel;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\Layout\Component as ColumnLayout;
use Filament\Tables\Concerns\HasRecords;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use KayedSpace\McpBridge\Audit\Redactor;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\FilamentActionTarget;
use KayedSpace\McpBridge\Data\FilamentRelationTarget;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Discovery\FilamentFieldReader;
use KayedSpace\McpBridge\Uploads\Uploads;
use KayedSpace\McpBridge\Uploads\UploadStore;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\LivewireManager;
use Livewire\Mechanisms\DataStore;

use function Livewire\trigger;

use LogicException;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Stringable;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Runs one Filament action headless: the page mounted the way Livewire
 * mounts it, never rendered, the action resolved, filled and called the way
 * the browser's modal would, and the outcome told apart.
 *
 * Filament offers no public way to run an action outside a Livewire
 * request or its testing harness, so this reaches for a handful of members
 * that are public but undocumented, and one that is protected. They are
 * listed once, in CONTRACT, and a release that lacks one is refused here
 * and in the lint rather than run half way.
 *
 * The caller has already put the actor on the panel guard and made that the
 * default guard: resource policies read the one, an action's authorize()
 * and its visible() closures read the other.
 */
class FilamentActionRunner
{
    /**
     * What to do about a release that lacks a member: the lowest Filament CI
     * runs has them all, and one newer than this package knows may have
     * dropped one. No version of Livewire is named, because the lowest that
     * works may be one with a known vulnerability.
     */
    public const REMEDY = 'update filament/filament to 5.12.1 or later, and livewire/livewire with it; if it is already, update kayedspace/laravel-mcp-bridge';

    /**
     * Every Filament and Livewire member a run relies on, by the class or
     * trait that declares it. A `$` marks a property. The properties on
     * Action, Component and Select are what the build-time reader inspects
     * to refuse a shape an agent cannot drive; without them it would stop
     * refusing quietly, so their absence refuses every action instead.
     */
    public const CONTRACT = [
        LivewireManager::class => ['new'],
        DataStore::class => ['get'],
        InteractsWithActions::class => ['$mountedActions', 'bootedInteractsWithActions', 'getAction', 'getMountedAction', 'getMountedActionSchema', 'callMountedAction'],
        InteractsWithTable::class => ['bootedInteractsWithTable', 'getTableRecord', 'getTable'],
        // What a relationship's table does to its rows before it shows them.
        HasRecords::class => ['hydratePivotRelationForTableRecords', 'applyPivotRecordKeyToTableQuery'],
        // What a list or a get answers from: the query the list page's table
        // runs, its page's override and every modifyQueryUsing() included,
        // and the state a list's search, sort, tab and filters are set on.
        Table::class => ['getQuery', 'getColumns', 'getFilters', 'getFilter', 'isSearchable', 'getExtraSearchableColumns', 'getSortableVisibleColumn', 'getHeaderActions', 'getRecordActions', 'hasColumnsLayout', 'getRelationship', 'hasPivotRecordKeys'],
        Column::class => ['isSortable', 'isGloballySearchable', 'isToggledHidden', 'isToggledHiddenByDefault', 'isHidden', 'record', '$isHidden', '$isVisible', '$isToggleable', '$isToggledHiddenByDefault'],
        // Who sees a column or an entry, asked of the page as the actor.
        ColumnLayout::class => ['$isHidden', '$isVisible'],
        RepeatableEntry::class => ['getItems'],
        ViewRecord::class => ['$record', 'defaultInfolist'],
        ListRecords::class => ['table', '$tableFilters', '$tableSearch', '$tableSort', '$activeTab', 'getCachedTabs', 'getFilteredSortedTableQuery'],
        BaseFilter::class => ['getFormSchema'],
        SelectFilter::class => ['$options', 'queriesRelationships', 'getAttribute', 'getRelationship', 'getRelationshipName', 'getRelationshipTitleAttribute'],
        InteractsWithSchemas::class => ['updatedInteractsWithSchemas'],
        // The pages' own forms and the relation managers on a record's page.
        CreateRecord::class => ['create'],
        EditRecord::class => ['save'],
        RelationManager::class => ['$ownerRecord', '$pageClass', 'canViewForRecord', 'getRelationshipName', 'getRelatedResource'],
        HasRelationManagers::class => ['getRelationManagers'],
        RelationManagerConfiguration::class => ['$relationManager', 'getProperties'],
        RelationGroup::class => ['getManagers', 'ownerRecord', 'pageClass'],
        // A nested resource's page, which finds its parent as it is mounted.
        Page::class => ['$parentRecord', 'mountParentRecord', 'getParentRecord'],
        // Its table is narrowed and ordered as a list page's is.
        InteractsWithRelationshipTable::class => ['$tableFilters', '$tableSearch', '$tableSort', '$activeTab', 'getCachedTabs', 'getFilteredSortedTableQuery'],
        // A page that manages a record's related records, and its table.
        ManageRelatedRecords::class => ['$record', 'canAccess', 'getRelationship', 'getRelationshipName', 'getRelatedResource'],
        RecordSaved::class => [],
        // What `expose = all` reads to find the actions a panel offers.
        InteractsWithHeaderActions::class => ['getCachedHeaderActions'],
        ActionGroup::class => ['getFlatActions'],
        Action::class => ['mount', 'isDisabled', 'isAuthorized', 'getStatus', 'callBeforeFormFilled', 'callAfterFormFilled', 'isWizard', 'record', 'getLabel', '$label', '$modalDescription', 'hasCustomModalHeading', 'getModalHeading', 'getModalDescription', '$url', '$extraModalFooterActions', '$schema', '$isConfirmationRequired', '$color', '$defaultColor', '$hasModal', '$isLivewireClickHandlerEnabled', '$modalSubmitAction', 'getActionFunction', 'getModel'],
        // The label of a layout around fields and a field's helper text, for
        // descriptions, and where each is kept, to leave out one that a
        // closure works out from the record.
        FormField::class => ['$hint', '$hintIcon', '$helperTextSchema', 'helperText'],
        Section::class => ['$heading'],
        HasLabel::class => ['$label'],
        Component::class => ['$childComponents', 'evaluate', 'getStatePath', 'getRawState', 'getContainer', 'isDehydrated', 'isDisabled', '$isDisabled', 'getChildSchema', 'getChildSchemas', 'getDefaultChildComponents', 'getDefaultState', 'isHidden', '$isHidden', '$isVisible', '$hiddenJs', '$visibleJs', '$afterStateHydrated', 'state', 'rawState', 'saveRelationshipsUsing', 'saveRelationshipsBeforeChildrenUsing'],
        // What a form does to a file nobody sends, so a run can leave it be,
        // and what it asks of one that is.
        BaseFileUpload::class => ['configureUsing', 'fetchFileInformation', 'reorderUploadedFilesUsing', 'isMultiple', '$acceptedFileTypes', '$maxSize', '$minSize'],
        // How a file that is sent reaches Livewire, and so Filament.
        FileUploadConfiguration::class => ['rules', 'disk', 'storage', 'directory', 'storeTemporaryFile'],
        TemporaryUploadedFile::class => ['createFromLivewire'],
        Fieldset::class => ['getLabel'],
        Text::class => ['getContent'],
        Select::class => ['$isMultiple', '$relationship', '$options', '$getSearchResultsUsing', 'getEnabledOptions', 'getSearchResults', 'getOptionsLimit'],
        // What marks a field as a password, so the reader refuses it as an input.
        TextInput::class => ['$isPassword', '$minValue', '$maxValue', '$isNumeric', '$isInteger'],
        // The limits the reader leaves to the call when a closure sets them.
        CanBeValidated::class => ['$isRequired', '$regexPattern', '$inValidationRuleValues', '$rules', 'isRequired'],
        CanBeLengthConstrained::class => ['$length', '$minLength', '$maxLength'],
        CanLimitItemsCount::class => ['$minItems', '$maxItems'],
        HasEnum::class => ['$enum'],
        HasOptions::class => ['$options'],
        Slider::class => ['$minValue', '$maxValue', '$rangePadding'],
        Schema::class => ['fill', 'getRawState', 'getComponents', 'getValidationRules', 'getFlatFields', 'getStatePath', 'isHidden', 'isDirectlyHidden', 'getParentComponent', 'operation', 'record', 'clearCachedChildSchemas'],
        // Each item's form, to answer its fields and for the choices they offer.
        Repeater::class => ['getItems', 'generateUuid', 'getSimpleField', '$relationship', 'hasRelationship', 'getCachedExistingRecords'],
        BlockList::class => ['getItems', 'generateUuid', 'getBlocks'],
        // The format, zone and range a date or time input is read in, for its description.
        DateTimePicker::class => ['$timezone', '$hasTime', '$minDate', '$maxDate', 'getTimezone', 'getInternalFormat', 'hasTime'],
        // The resource a related page's records, and a relationship filter's, belong to.
        Panel::class => ['getModelResource'],
        ActionCalled::class => [],
        ActionStatus::class => [],
        // Caught by name: a class that no longer exists never matches. A halt
        // would then answer as a server error after its writes, and an action
        // the page has not would read as one whose form failed.
        ActionNotResolvableException::class => [],
        Halt::class => [],
        Cancel::class => [],
    ];

    /** The Livewire functions a run calls, beside the members above. */
    public const FUNCTIONS = ['Livewire\trigger', 'Filament\Support\original_request'];

    public function __construct(
        protected LivewireManager $livewire,
        protected DataStore $store,
        protected Container $container,
        protected Dispatcher $events,
        protected Redactor $redactor,
        protected FilamentFieldReader $fields,
        protected UploadStore $uploads,
    ) {}

    /**
     * Why a form field would hand the agent's AI company a secret, or null
     * when it would not: the form marks it as a password, or it is named in
     * `security.redact` or `security.withhold`, matched as those match an
     * output key. Read from the setting, never evaluated, and a closure
     * counts as yes: the same field is a password for whoever it is one for.
     */
    public function secret(Component $component, string $path): ?string
    {
        if (! $component instanceof FormField || $component instanceof Hidden) {
            return null;
        }

        if ($component instanceof TextInput) {
            $password = (new ReflectionProperty($component, 'isPassword'))->getValue($component);

            if ($password === true || $password instanceof Closure) {
                return 'the form marks it as a password';
            }
        }

        return match (true) {
            $this->redactor->isSecret($path) => 'security.redact names it',
            $this->redactor->isWithheld($path) => 'security.withhold names it',
            default => null,
        };
    }

    /**
     * Whether a field works its choices out when asked, from the answers
     * before it or anything else a closure reads, rather than having them
     * written down. In a form built per record every choice does: the form
     * writes down the record's own. A relationship's or a search's choices
     * are rows of the database, which an agent finds through a read tool.
     *
     * @phpstan-assert-if-true Select|Radio|CheckboxList|ToggleButtons $component
     */
    public function worksOutOptions(Component $component, bool $perRecord = false): bool
    {
        if (! $component instanceof Select && ! $component instanceof Radio && ! $component instanceof CheckboxList && ! $component instanceof ToggleButtons) {
            return false;
        }

        $setting = fn (string $name): mixed => property_exists($component, $name) ? (new ReflectionProperty($component, $name))->getValue($component) : null;

        return ($perRecord || $setting('options') instanceof Closure)
            && $setting('relationship') === null
            && $setting('getSearchResultsUsing') === null;
    }

    /**
     * Whether a select's choices come only from its search, with no list
     * written down and no relationship: the panel shows them as someone types.
     *
     * @phpstan-assert-if-true =Select $component
     */
    public function searchesOptions(Component $component): bool
    {
        if (! $component instanceof Select) {
            return false;
        }

        $setting = fn (string $name): mixed => property_exists($component, $name) ? (new ReflectionProperty($component, $name))->getValue($component) : null;

        return $setting('getSearchResultsUsing') instanceof Closure
            && $setting('relationship') === null
            && blank($setting('options'));
    }

    /**
     * Whether a select is the one an attach or an associate finds its record
     * with. Filament gives it a search and, for one it preloads, a list too.
     *
     * @phpstan-assert-if-true =Select $component
     */
    public function selectsRecord(Component $component): bool
    {
        if (! $component instanceof Select || $component->getName() !== 'recordId') {
            return false;
        }

        $setting = fn (string $name): mixed => (new ReflectionProperty($component, $name))->getValue($component);

        return $setting('getSearchResultsUsing') instanceof Closure
            && $setting('options') instanceof Closure
            && $setting('relationship') === null;
    }

    /**
     * The choices a field of the filled form offers now, as value and label,
     * or null when the form has no such field.
     *
     * @param  bool  $records  whether the tool offers a search of the records an attach or an associate takes
     * @return list<array{value: string, label: string}>|null
     */
    protected function choices(Schema $schema, string $prefix, string $name, bool $perRecord = false, string $search = '', bool $records = false): ?array
    {
        foreach ($schema->getFlatFields(withHidden: true) as $component) {
            $path = (string) $component->getStatePath();

            if ((str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path) !== $name) {
                continue;
            }

            if ($this->searchesOptions($component) || ($records && $this->selectsRecord($component))) {
                return $this->found($component, $search);
            }

            if ($this->worksOutOptions($component, $perRecord)) {
                return $this->offered($component);
            }
        }

        return null;
    }

    /**
     * What the panel's search box shows for this text, as value and label,
     * as many as the field's options limit allows.
     *
     * @return list<array{value: string, label: string}>
     */
    protected function found(Select $component, string $search): array
    {
        if ($component->isHidden()) {
            return [];
        }

        $choices = [];

        foreach (array_slice($component->getSearchResults($search), 0, $component->getOptionsLimit(), true) as $value => $label) {
            $choices[] = ['value' => (string) $value, 'label' => trim(strip_tags($label))];
        }

        return $choices;
    }

    /**
     * What one field offers now, as value and label: nothing when it is
     * hidden, its groups flattened, and an option disableOptionWhen()
     * refuses left out.
     *
     * @return list<array{value: string, label: string}>
     */
    protected function offered(Select|Radio|CheckboxList|ToggleButtons $component): array
    {
        if ($component->isHidden()) {
            return [];
        }

        $choices = [];

        foreach ($component->getEnabledOptions() as $value => $label) {
            $choices[] = ['value' => (string) $value, 'label' => trim(strip_tags($label))];
        }

        return $choices;
    }

    /**
     * What a field of a list's items offers in each item sent, named by the
     * item's place in the list, `slots.0.time`, as the agent sent it rather
     * than by the key Filament gives the item.
     *
     * @return list<array{path: string, options: list<array{value: string, label: string}>}>
     */
    protected function itemChoices(Schema $schema, string $prefix, string $name, bool $perRecord, string $at = ''): array
    {
        [$list, $rest] = explode('.*.', $name, 2) + [1 => ''];
        $items = [];

        foreach ($schema->getFlatFields(withHidden: true) as $component) {
            $path = (string) $component->getStatePath();

            if ((str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path) !== $list || ! $component instanceof Repeater) {
                continue;
            }

            // Each item's own form, as the Repeater builds it for the answers.
            foreach (array_values($component->getItems()) as $place => $item) {
                $within = "{$at}{$list}.{$place}.";

                if (str_contains($rest, '*')) {
                    $items = [...$items, ...$this->itemChoices($item, $item->getStatePath().'.', $rest, $perRecord, $within)];
                } elseif (($choices = $this->choices($item, $item->getStatePath().'.', $rest, $perRecord)) !== null) {
                    $items[] = ['path' => $within.$rest, 'options' => $choices];
                }
            }
        }

        return $items;
    }

    /**
     * What a field offers for the answers given, and nothing run: the form
     * already filled as a person fills it, and the field asked for its
     * options the way the panel asks when it shows them. A field of a
     * list's items is answered for each item, and one of a form built per
     * record is named under `data`, where its answers are.
     */
    protected function answerChoices(?Schema $schema, string $prefix, ToolCall $call): SourceResult
    {
        $name = $call->argument(ToolCall::OPTIONS_FOR);
        $name = is_string($name) ? $name : '';
        $perRecord = in_array('filament:data', $call->definition->input->get('data')->origin ?? [], true);
        $field = $perRecord && str_starts_with($name, 'data.') ? substr($name, 5) : $name;

        if ($call->definition->target instanceof FilamentActionTarget && $this->covers($this->withheldInput($call->definition->target), Field::unstarred($field))) {
            return SourceResult::failed(422, ['message' => 'The input was not valid.', 'errors' => [
                ToolCall::OPTIONS_FOR => ["[{$name}] is never taken from an agent here, so it offers no choices."],
            ]]);
        }

        if ($schema !== null && str_contains($field, '*')) {
            return SourceResult::ok(['data' => ['options_for' => $name, 'items' => $this->itemChoices($schema, $prefix, $field, $perRecord, $perRecord ? 'data.' : '')]]);
        }

        $search = $call->argument(ToolCall::SEARCH);
        $choices = $schema === null ? null : $this->choices($schema, $prefix, $field, $perRecord, is_string($search) ? $search : '', $this->offers($call, $name));

        if ($choices === null) {
            return SourceResult::failed(422, ['message' => 'The input was not valid.', 'errors' => [
                ToolCall::OPTIONS_FOR => ["This form has no field [{$name}] whose choices depend on other answers."],
            ]]);
        }

        return SourceResult::ok(['data' => ['options_for' => $name, 'options' => $choices]]);
    }

    /**
     * Whether the tool was compiled to answer a field's choices. The search
     * an attach finds its record with is left out where its labels would
     * show a withheld field, and an error must not list them either.
     */
    protected function offers(ToolCall $call, string $name): bool
    {
        return in_array($name, $call->definition->input->get(ToolCall::OPTIONS_FOR)->enum ?? [], true);
    }

    /**
     * The fields of a form that would hand over a secret, by path, each with
     * why. Walked through every component, a Repeater's item and a
     * Builder's blocks included, as uploads are: a field inside one is still
     * typed in by whoever fills the form.
     *
     * @return array<string, string>
     */
    public function secrets(Schema $schema, string $prefix): array
    {
        $secrets = [];

        foreach ($schema->getFlatFields(withHidden: true) as $component) {
            $path = (string) $component->getStatePath();
            $secrets = [...$secrets, ...$this->secretsUnder($component, str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path)];
        }

        return $secrets;
    }

    /**
     * The components written inside one, a Repeater's item and a Builder's
     * blocks included, whatever items it holds.
     *
     * @return array<mixed>
     */
    public function children(Component $component): array
    {
        try {
            $children = $component->getDefaultChildComponents();
        } catch (Throwable) {
            // Built by a closure that needs a record; nothing to read.
            return [];
        }

        return $children instanceof Schema ? $children->getComponents(withHidden: true) : $children;
    }

    /** A file field, or one anywhere inside, a list with no item yet to show it included. */
    public function holdsFile(Component $component): bool
    {
        if ($component instanceof BaseFileUpload) {
            return true;
        }

        foreach ($this->children($component) as $child) {
            if ($child instanceof Component && $this->holdsFile($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether `withhold_input` keeps the field at a path out of the answers:
     * named itself, inside one named, or a list with one named in its items.
     *
     * @param  list<string>  $withheld  paths without list stars
     */
    public function keptOut(array $withheld, string $path): bool
    {
        return $this->covers($withheld, $path)
            || array_filter($withheld, fn (string $name): bool => str_starts_with($name, "{$path}.")) !== [];
    }

    /** @return array<string, string> */
    protected function secretsUnder(Component $component, string $path): array
    {
        $reason = $this->secret($component, $path);
        $secrets = $reason === null ? [] : [$path => $reason];

        foreach ($this->children($component) as $child) {
            if ($child instanceof Component) {
                $within = $child instanceof FormField ? $child->getName() : (string) $child->getStatePath(isAbsolute: false);
                $secrets = [...$secrets, ...$this->secretsUnder($child, $within === '' ? $path : "{$path}.{$within}")];
            }
        }

        return $secrets;
    }

    /**
     * The secret fields an entry serves anyway, by path: `accept_secrets`,
     * read when called, as `security.redact` is.
     *
     * @return list<string>
     */
    public function acceptedSecrets(FilamentActionTarget $target): array
    {
        return $this->names($this->settings($target)['accept_secrets'] ?? null);
    }

    /**
     * The fields an agent never fills, by path without list stars:
     * `withhold_input`, the resource's and the entry's, read when called as
     * `accept_secrets` is, and what the attributes withhold, as compiled
     * into the target.
     *
     * @return list<string>
     */
    public function withheldInput(FilamentActionTarget $target): array
    {
        $resources = $this->container->make('config')->get('mcp-bridge.sources.filament.resources');
        $withheld = [...$this->names($this->settings($target)['withhold_input'] ?? null), ...$target->withholdInput];

        // The resource's own, and on a relationship's form the related resource's.
        foreach (array_filter([$target->resource, self::relatedResource($target->resource, $target->page, $target->relation, Filament::getPanels()[$target->panel] ?? null)]) as $resource) {
            $settings = is_array($resources) && is_array($resources[$resource] ?? null) ? $resources[$resource] : [];
            $withheld = [...$withheld, ...$this->names($settings['withhold_input'] ?? null)];
        }

        return array_map(Field::unstarred(...), $withheld);
    }

    /** @return array<array-key, mixed> the target's own entry under `actions` */
    protected function settings(FilamentActionTarget $target): array
    {
        $configured = $this->container->make('config')->get('mcp-bridge.sources.filament.actions');
        $settings = is_array($configured) && is_array($configured[$target->resource] ?? null) ? ($configured[$target->resource][$target->entry()] ?? null) : null;

        return is_array($settings) ? $settings : [];
    }

    /** @return list<string> */
    protected function names(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }

    /**
     * The first member this release lacks, named, or null when every one is
     * there. Asked at build time, so the lint says so, and again before
     * every run, so a release swapped under a compiled manifest is refused
     * rather than driven through a path that is no longer there.
     */
    public function missing(): ?string
    {
        foreach ($this->contract() as $class => $members) {
            if (! class_exists($class) && ! trait_exists($class) && ! enum_exists($class)) {
                return $class;
            }

            foreach ($members as $member) {
                $exists = str_starts_with($member, '$')
                    ? property_exists($class, substr($member, 1))
                    : method_exists($class, $member);

                if (! $exists) {
                    return "{$class}::{$member}";
                }
            }
        }

        foreach (self::FUNCTIONS as $function) {
            if (! function_exists($function)) {
                return "{$function}()";
            }
        }

        return null;
    }

    /**
     * The installed release and the first member it lacks, in words a refusal
     * can carry, or null when every one is there.
     */
    public function unsupported(): ?string
    {
        $missing = $this->missing();

        return $missing === null ? null : self::versions()." lacks [{$missing}]";
    }

    /** @return array<string, list<string>> */
    protected function contract(): array
    {
        return self::CONTRACT;
    }

    /** What is installed, in words a refusal can carry. */
    public static function versions(): string
    {
        $version = fn (string $package): string => InstalledVersions::isInstalled($package)
            ? (InstalledVersions::getPrettyVersion($package) ?? 'unknown')
            : 'not installed';

        return 'filament/filament '.$version('filament/filament').' with livewire/livewire '.$version('livewire/livewire');
    }

    /** @param class-string<resource> $resource */
    public function run(FilamentActionTarget $target, string $resource, ToolCall $call, bool $preview = false): SourceResult
    {
        $unsupported = $this->unsupported();

        if ($unsupported !== null) {
            return SourceResult::failed(500, [
                'message' => "This Filament action cannot run here: {$unsupported}, which running an action relies on.",
            ], null, ['code' => 'MCP_BRIDGE_SERVER_ERROR']);
        }

        $page = self::pageClass($resource, $target->page);

        if ($page === null) {
            return SourceResult::failed(500, ['message' => "The resource no longer has the [{$target->page}] page this action was on."]);
        }

        $previousRedirector = $this->container->make('redirect');
        $undo = $this->keepStoredPaths();

        try {
            // Nothing to find first: the page's own mount asks whether the
            // person may create, or see the list.
            if ($target->page === 'create') {
                return $this->onForm($page, null, $call, $preview);
            }

            if ($target->page === 'index') {
                return $this->onPage($target, $page, null, $call, $preview);
            }

            $key = $call->argument(FilamentExecutor::keyName($resource));

            if (! is_int($key) && ! is_string($key)) {
                return self::notFound();
            }

            if ($target->page === 'table') {
                return $this->onTable($target, $resource, $page, $key, $call, $preview);
            }

            // Through the resource's own query first, as `get` does, so a
            // record it does not show is not found, with the answer a missing
            // one gets, before any page or action is asked about it.
            if (self::record($resource, $key) === null) {
                return self::notFound();
            }

            return match (true) {
                is_subclass_of($page, ManageRelatedRecords::class) => $this->onRelatedPage($target, $page, $key, $call, $preview),
                $target->relation !== null => $this->onRelation($target, $resource, $page, $key, $call, $preview),
                $target->page === 'edit' && $target->action === 'save' => $this->onForm($page, $key, $call, $preview),
                default => $this->onPage($target, $page, $key, $call, $preview),
            };
        } finally {
            // Livewire swaps the redirector for the component it boots and
            // puts it back when it dehydrates one, which a page that is
            // never rendered never is.
            $this->container->instance('redirect', $previousRedirector);
            $undo();
        }
    }

    /**
     * A stored path Filament cannot find on the disk is dropped as a form
     * fills, and the save that follows writes null over it. A person sees
     * the empty field; an agent never sees a file at all, so for its run
     * each file field keeps the path it was given. Set last, over what the
     * field's own class sets, and undone with the closure given back.
     */
    protected function keepStoredPaths(): Closure
    {
        $undo = BaseFileUpload::configureUsing(function (BaseFileUpload $file): void {
            $hydrate = (new ReflectionProperty($file, 'afterStateHydrated'))->getValue($file);

            $file->afterStateHydrated(function (BaseFileUpload $component) use ($hydrate): void {
                $component->fetchFileInformation(false);
                $component->evaluate($hydrate);
            });
        }, isImportant: true);

        return $undo instanceof Closure ? $undo : fn (): null => null;
    }

    /** @param class-string<Page> $class */
    protected function onPage(FilamentActionTarget $target, string $class, int|string|null $key, ToolCall $call, bool $preview): SourceResult
    {
        $page = $this->mount($class, $key === null ? [] : ['record' => $key]);

        return $page instanceof SourceResult
            ? $page
            : $this->runAction($page, $target->action, [], $call, $key === null, $preview);
    }

    /**
     * A record action of the list page's table, on the row the call names.
     *
     * @param  class-string<resource>  $resource
     * @param  class-string<Page>  $class
     */
    protected function onTable(FilamentActionTarget $target, string $resource, string $class, int|string $key, ToolCall $call, bool $preview): SourceResult
    {
        $page = $this->mount($class, []);
        $record = $page instanceof SourceResult ? $page : $this->tableRow($page, $resource, $key, $call);

        if ($page instanceof SourceResult || $record instanceof SourceResult) {
            return $record;
        }

        $recordKey = $record->getKey();

        return $this->runAction($page, $target->action, [
            'table' => true,
            'recordKey' => is_int($recordKey) || is_string($recordKey) ? (string) $recordKey : '',
        ], $call, false, $preview);
    }

    /**
     * The record a call names on the resource's list page, mounted for the
     * actor: what a record action of its table acts on, for a confirmation
     * to name.
     *
     * @param  class-string<resource>  $resource
     */
    public function tableRecord(string $resource, int|string $key, ToolCall $call): Model|SourceResult
    {
        return $this->onTablePage($resource, fn (Page $page): Model|SourceResult => $this->tableRow($page, $resource, $key, $call));
    }

    /**
     * The row of a list page's table that a call names, with the tab and the
     * filters the call sets, as a person sets them before they click.
     *
     * The table has to find it, through its own query, because an action on
     * a record it does not show is one the person could not have clicked. So
     * does the resource, as for any record, except that a call which narrows
     * the table may name what it then lists: a table can show what no page
     * of the resource opens, such as a deleted record, to be restored there.
     *
     * @param  class-string<resource>  $resource
     */
    protected function tableRow(Page $page, string $resource, int|string $key, ToolCall $call): Model|SourceResult
    {
        if (! $page instanceof HasTable) {
            return self::notFound();
        }

        $narrows = $page instanceof ListRecords && $this->narrows($call);
        $errors = $narrows ? $this->narrowRows($page, $call) : [];

        if ($errors !== []) {
            return self::refusedInputs($errors);
        }

        $record = self::record($resource, $key) ?? ($narrows ? $this->listedRecord($page, $resource, $key) : null);
        $recordKey = $record?->getKey();

        return $record === null || (! is_int($recordKey) && ! is_string($recordKey)) || $page->getTableRecord((string) $recordKey) === null
            ? self::notFound()
            : $record;
    }

    /**
     * A record among those the list shows as it is narrowed, by the key the
     * resource finds one by. Null too for a key the model's binding refuses.
     *
     * @param  class-string<resource>  $resource
     */
    protected function listedRecord(ListRecords $page, string $resource, int|string $key): ?Model
    {
        $query = $page->getFilteredSortedTableQuery();

        if (! $query instanceof Builder) {
            return null;
        }

        $model = $query->getModel();

        try {
            $named = $model->resolveRouteBindingQuery($model->newQueryWithoutScopes(), $key, FilamentExecutor::keyName($resource));
        } catch (ModelNotFoundException) {
            return null;
        }

        return $query->whereIn($model->getQualifiedKeyName(), $named->select($model->getQualifiedKeyName()))->first();
    }

    /**
     * A relation manager's action, on the owner's edit or view page: the
     * page is mounted first, for the access check its mount makes, then the
     * relation manager, which the page would only render for a person
     * `canViewForRecord()` allows. A record action finds the related record
     * through the relation manager's own table query.
     *
     * @param  class-string<resource>  $resource
     * @param  class-string<Page>  $ownerClass
     */
    protected function onRelation(FilamentActionTarget $target, string $resource, string $ownerClass, int|string $key, ToolCall $call, bool $preview): SourceResult
    {
        $livewire = $this->mountRelation($resource, $ownerClass, (string) $target->relation, $key);

        if ($livewire instanceof SourceResult) {
            return $livewire;
        }

        $context = $this->relatedContext($livewire, $call);

        return $context instanceof SourceResult
            ? $context
            : $this->runAction($livewire, $target->action, $context, $call, ! isset($context['recordKey']), $preview);
    }

    /**
     * The relation manager as the owner's page opens it for this person: the
     * page mounted, then the manager it shows them for the relationship,
     * given the owner and whatever the page gives it.
     *
     * @param  class-string<resource>  $resource
     * @param  class-string<Page>  $ownerClass
     */
    protected function mountRelation(string $resource, string $ownerClass, string $relation, int|string $key): RelationManager|SourceResult
    {
        if (self::relationManager($resource, $relation) === null) {
            return SourceResult::failed(500, ['message' => "The resource no longer has the [{$relation}] relation manager this tool was on."]);
        }

        $owner = $this->mount($ownerClass, ['record' => $key]);

        if ($owner instanceof SourceResult) {
            return $owner;
        }

        $ownerRecord = null;
        $manager = null;

        if ($owner instanceof EditRecord || $owner instanceof ViewRecord) {
            $ownerRecord = $owner->getRecord();
            // Asked of the page, which may show fewer managers than the
            // resource registers, or give one of them something of its own.
            $shown = array_map(
                fn (mixed $entry): mixed => $entry instanceof RelationGroup ? $entry->ownerRecord($ownerRecord)->pageClass($ownerClass) : $entry,
                $owner->getRelationManagers(),
            );
            $manager = self::byRelationship($shown)[$relation] ?? null;
        }

        if ($manager === null || ! self::managerClass($manager)::canViewForRecord($ownerRecord, $ownerClass)) {
            return SourceResult::failed(403, ['message' => 'This user may not see these related records. Do not retry.']);
        }

        $livewire = $this->relationComponent($manager, $ownerRecord, $ownerClass);
        trigger('mount', $livewire, [], null, null, []);

        return $livewire;
    }

    /**
     * A relation manager given what the page gives it when it renders one:
     * the owner, the page, and the properties its make() was called with,
     * any of which its table may narrow its records by.
     *
     * @param  class-string<RelationManager>|RelationManagerConfiguration  $manager
     * @param  class-string<Page>  $page
     */
    public function relationComponent(string|RelationManagerConfiguration $manager, Model $owner, string $page): RelationManager
    {
        $livewire = $this->livewire->new(self::managerClass($manager));

        if (! $livewire instanceof RelationManager) {
            throw new LogicException('['.self::managerClass($manager).'] is not a relation manager.');
        }

        foreach ($manager instanceof RelationManagerConfiguration ? $manager->getProperties() : [] as $name => $value) {
            // What is no property is the page's own business, such as `lazy`.
            if (property_exists($livewire, $name) && (new ReflectionProperty($livewire, $name))->isPublic()) {
                $livewire->{$name} = $value;
            }
        }

        $livewire->ownerRecord = $owner;
        $livewire->pageClass = $page;

        return $livewire;
    }

    /**
     * An action of a page that manages a record's related records: the page
     * mounted for the owner, which the resource finds and the page's own
     * access check is asked about, then an action of its header, on the
     * owner, or of its table, as a relation manager's is.
     *
     * @param  class-string<ManageRelatedRecords>  $class
     */
    protected function onRelatedPage(FilamentActionTarget $target, string $class, int|string $key, ToolCall $call, bool $preview): SourceResult
    {
        $page = $this->mount($class, ['record' => $key]);

        if ($page instanceof SourceResult) {
            return $page;
        }

        if ($target->relation === null || ! $page instanceof HasTable) {
            return $this->runAction($page, $target->action, [], $call, false, $preview);
        }

        $context = $this->relatedContext($page, $call);

        return $context instanceof SourceResult
            ? $context
            : $this->runAction($page, $target->action, $context, $call, ! isset($context['recordKey']), $preview);
    }

    /**
     * What an action of a relationship's table mounts with: for a record
     * action, the related record the call names, found through the table's
     * own query, so another owner's record, or one the table hides, is not
     * found.
     *
     * @return array<string, mixed>|SourceResult
     */
    protected function relatedContext(HasTable $livewire, ToolCall $call): array|SourceResult
    {
        $context = ['table' => true];

        foreach ($call->definition->input->fields as $path => $field) {
            if (in_array('filament:related', $field->origin, true)) {
                $related = $call->argument($path);

                if (! is_int($related) && ! is_string($related)) {
                    return self::notFound();
                }

                // A table that lets a record be attached twice finds a row by
                // the key of its link, which tells the two apart.
                $table = $livewire->getTable();
                $relationship = $table->getRelationship();
                $model = $relationship instanceof BelongsToMany && $table->hasPivotRecordKeys() ? $relationship->getPivotClass() : $table->getModel();

                // A key the model's binding refuses, such as a malformed
                // UUID, finds nothing, before the database sees it.

                try {
                    if ($model !== null && ($instance = $this->container->make($model)) instanceof Model) {
                        $instance->resolveRouteBindingQuery($instance->newQuery(), $related, $instance->getKeyName());
                    }
                } catch (ModelNotFoundException) {
                    return self::notFound();
                }

                if ($livewire instanceof RelationManager || $livewire instanceof ManageRelatedRecords) {
                    $errors = $this->narrowRows($livewire, $call);

                    if ($errors !== []) {
                        return self::refusedInputs($errors);
                    }
                }

                if ($livewire->getTableRecord((string) $related) === null) {
                    return self::notFound();
                }

                $context['recordKey'] = (string) $related;
            }
        }

        return $context;
    }

    /**
     * Mounts the action on the component the way its modal opens, then runs
     * it with the agent's answers.
     *
     * @param  array<string, mixed>  $context
     * @param  bool  $recordless  whether the action makes a record rather than changing one
     */
    protected function runAction(Page|RelationManager $livewire, string $name, array $context, ToolCall $call, bool $recordless, bool $preview): SourceResult
    {
        $livewire->mountedActions[] = ['name' => $name, 'arguments' => [], 'context' => $context];
        $index = array_key_last($livewire->mountedActions);
        $action = $livewire->getMountedAction();

        // Asked here, whatever the release does on its own: some releases
        // resolve an action the person is not authorised for and leave the
        // refusal to the modal that never opens.
        if (! $action instanceof Action || $action->isDisabled() || ! $action->isAuthorized()) {
            return SourceResult::failed(403, ['message' => 'This action is not available to this user for this record. Do not retry.']);
        }

        $schema = (new ReflectionMethod($livewire, 'getMountedActionSchema'))->invokeArgs($livewire, ['mountedAction' => $action]);
        $schema = $schema instanceof Schema ? $schema : null;
        $prefix = "mountedActions.{$index}.data.";
        $perRecord = in_array('filament:data', $call->definition->input->get('data')->origin ?? [], true);
        $data = $perRecord ? $this->perRecordData($schema, $prefix, $call, $recordless) : $this->data($call, $recordless);

        if ($data instanceof SourceResult) {
            return $data;
        }

        return $this->refusedAnswers($schema, $prefix, $data, $call, $perRecord ? 'data.' : '')
            ?? $this->call($livewire, $action, $schema, $prefix, $data, $call, $preview);
    }

    /**
     * An answer no agent may give, refused with the form's secrets named for
     * the audit trail: what was sent for one is not written down either.
     *
     * @param  array<string, mixed>  $sent
     */
    protected function refusedAnswers(?Schema $schema, string $prefix, array $sent, ToolCall $call, string $keyedAs): ?SourceResult
    {
        $refused = $this->withheldSent($schema, $prefix, $sent, $call, $keyedAs)
            ?? $this->secretsSent($schema, $prefix, $sent, $call, $keyedAs);

        if ($refused === null || $schema === null) {
            return $refused;
        }

        return SourceResult::failed($refused->status, $refused->payload, meta: [
            'audit_mask' => array_map(fn (string $path): string => $keyedAs.$path, array_keys($this->secrets($schema, $prefix))),
        ]);
    }

    /**
     * A field `withhold_input` names among the answers, refused by name
     * wherever it is sent: at the top, under a form's `data`, or in a
     * list's items. A list whose items hold such a field is refused whole,
     * since its items carry no key: a list an agent sends would drop or
     * move values it never saw onto other items.
     *
     * @param  array<array-key, mixed>  $sent
     */
    protected function withheldSent(?Schema $schema, string $prefix, array $sent, ToolCall $call, string $keyedAs): ?SourceResult
    {
        $errors = [];
        // A field kept out at the top is hidden, which the answers drop: read what was sent.
        $sent = $keyedAs === '' ? $call->arguments : $sent;
        $lists = [];

        $withheld = $call->definition->target instanceof FilamentActionTarget ? $this->withheldInput($call->definition->target) : [];
        $files = $this->filePaths($call);

        foreach ($schema?->getFlatFields(withHidden: true) ?? [] as $component) {
            $path = (string) $component->getStatePath();
            $lists[] = $path = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;

            // A list whose items turn out to hold a file for this record.
            if (! $this->keptOut($withheld, $path) && Arr::has($sent, $path) && $this->holdsFile($component) && ! ($component instanceof BaseFileUpload && in_array($path, $files, true))) {
                $errors[$keyedAs.$path] = ["[{$path}] holds a file, which no agent sends here; leave [{$path}] out."];
            }
        }

        foreach ($withheld as $path) {
            // A field of the form that holds the named one is a list of items.
            $list = array_values(array_filter($lists, fn (string $field): bool => str_starts_with($path, "{$field}.") && Arr::has($sent, $field)))[0] ?? null;

            if ($list !== null) {
                $errors[$keyedAs.$list] = ["[{$list}] holds [{$path}] in its items, which is never taken from an agent here, and a list sent would drop or move the saved values onto other items; leave [{$list}] out."];
            } elseif ($this->holds($sent, explode('.', $path))) {
                $errors[$keyedAs.$path] = ["[{$path}] is never taken from an agent here; leave it out."];
            }
        }

        return $errors === [] ? null : self::refusedInputs($errors);
    }

    /**
     * Whether the answers hold a value at the path, in any of a list's items.
     *
     * @param  list<string>  $segments
     */
    protected function holds(mixed $sent, array $segments): bool
    {
        if (! is_array($sent) || $segments === []) {
            return false;
        }

        if (array_is_list($sent)) {
            return array_filter($sent, fn (mixed $item): bool => $this->holds($item, $segments)) !== [];
        }

        $name = array_shift($segments);

        return array_key_exists($name, $sent) && ($segments === [] || $this->holds($sent[$name], $segments));
    }

    /**
     * Whether a path is one of those named, or inside one.
     *
     * @param  list<string>  $names
     */
    protected function covers(array $names, string $path): bool
    {
        foreach ($names as $name) {
            if ($path === $name || str_starts_with($path, "{$name}.")) {
                return true;
            }
        }

        return false;
    }

    /**
     * A secret among the answers, refused when called as well as when the
     * manifest compiled: a form built per record, or a manifest compiled
     * before this release refused the field, still reaches here.
     *
     * @param  array<string, mixed>  $sent
     */
    protected function secretsSent(?Schema $schema, string $prefix, array $sent, ToolCall $call, string $keyedAs): ?SourceResult
    {
        $target = $call->definition->target;
        $accepted = $target instanceof FilamentActionTarget ? $this->acceptedSecrets($target) : [];
        // Never asked for, so never handed over: refused by name if sent.
        $withheld = $target instanceof FilamentActionTarget ? $this->withheldInput($target) : [];
        $errors = [];

        foreach ($schema === null ? [] : $this->secrets($schema, $prefix) as $path => $reason) {
            $top = explode('.', $path, 2)[0];

            if (array_key_exists($top, $sent) && ! in_array($path, $accepted, true) && ! $this->covers($withheld, $path)) {
                $errors[$keyedAs.$top] = ["[{$top}] is a secret this tool does not take, because {$reason}: an agent's answers pass through the company that runs it."];
            }
        }

        return $errors === [] ? null : self::refusedInputs($errors);
    }

    /**
     * The answers to a form built for this record, taken as one object and
     * held to what that form is: a field it does not have, a Hidden one, a
     * file and one filled from the signed-in user are refused by name, as
     * an unknown argument is refused everywhere else.
     *
     * @return array<string, mixed>|SourceResult
     */
    protected function perRecordData(?Schema $schema, string $prefix, ToolCall $call, bool $recordless): array|SourceResult
    {
        $sent = $call->argument('data');
        $sent = is_array($sent) ? $sent : [];
        $fields = [];
        // A file kept out by name is refused by it, and leaves its group be.
        $withheld = $call->definition->target instanceof FilamentActionTarget ? $this->withheldInput($call->definition->target) : [];

        foreach ($schema?->getFlatFields(withHidden: true) ?? [] as $component) {
            $path = (string) $component->getStatePath();
            $path = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
            $top = explode('.', $path, 2)[0];
            $fields[$top] = ($fields[$top] ?? false) || (! $component instanceof Hidden && (! $this->holdsFile($component) || $this->keptOut($withheld, $path)));
        }

        $fromAuth = $this->names($this->container->make('config')->get('mcp-bridge.security.fill_from_auth'));
        $errors = [];

        foreach (array_keys($sent) as $name) {
            if (in_array($name, $fromAuth, true)) {
                $errors["data.{$name}"] = ["[{$name}] is filled from the signed-in user, never sent."];
            } elseif (! ($fields[$name] ?? false)) {
                $errors["data.{$name}"] = ["This form has no [{$name}] field an agent can fill for this record."];
            }
        }

        if ($errors !== []) {
            return self::refusedInputs($errors);
        }

        foreach ($fromAuth as $name) {
            if ($recordless && isset($fields[$name])) {
                $sent[$name] = $call->filledFromActor();
            }
        }

        /** @var array<string, mixed> $sent keys checked above */
        return $sent;
    }

    /**
     * A create or edit page's own form, filled and submitted as its Create
     * or Save button does. An edit fills the agent's answers over the
     * record's, so a call names only what it changes. Filament catches a
     * halt inside create() and save() itself, so success is the saved event
     * for this page and nothing else. A preview is filled and not submitted:
     * a page has no modal whose words it could state, only the zones its
     * times are read in.
     *
     * @param  class-string<Page>  $class
     */
    protected function onForm(string $class, int|string|null $key, ToolCall $call, bool $preview = false): SourceResult
    {
        $page = $this->mount($class, $key === null ? [] : ['record' => $key]);

        if ($page instanceof SourceResult) {
            return $page;
        }

        if (! $page instanceof CreateRecord && ! $page instanceof EditRecord) {
            return SourceResult::failed(500, ['message' => "[{$class}] is not a create or edit page."]);
        }

        $saved = false;
        $listener = function (mixed $record = null, mixed $data = null, mixed $page = null) use (&$saved, $class): void {
            if ($page instanceof $class) {
                $saved = true;
            }
        };

        $mailbox = class_exists(NotificationMailbox::class) ? $this->container->make(NotificationMailbox::class) : null;
        $notifications = $mailbox === null ? null : $this->captureNotifications();
        $this->events->listen(RecordSaved::class, $listener);

        $schema = null;
        $files = [];

        try {
            $schema = $page->getSchema('form');
            $schema = $schema instanceof Schema ? $schema : null;
            $data = $this->data($call, $key === null);

            if (($refused = $this->refusedAnswers($schema, 'data.', $data, $call, '')) !== null) {
                return $refused;
            }

            if ($schema !== null) {
                $files = $preview ? [] : $this->files($call);
                $this->fill($page, $schema, 'data.', $data, $call, $files);
            }

            if ($call->asksOptions()) {
                return $this->answerChoices($schema, 'data.', $call);
            }

            $zones = $this->zones($schema, 'data.', '');

            if ($preview) {
                return SourceResult::ok($zones === [] ? [] : ['time_zones' => $zones]);
            }

            $page instanceof CreateRecord ? $page->create() : $page->save();
        } catch (Halt|Cancel) {
            return $this->stopped($notifications);
        } catch (ValidationException $exception) {
            return $this->invalid($exception, 'data.', $schema, $call);
        } finally {
            $this->discard($files);
            $this->forget($listener, RecordSaved::class);

            if ($mailbox !== null) {
                $this->container->instance(NotificationMailbox::class, $mailbox);
            }
        }

        if (! $saved) {
            return $this->stopped($notifications);
        }

        return $this->ran($page, $page instanceof CreateRecord ? 'create' : 'save', $page->getRecord()?->getKey(), $notifications, $zones);
    }

    /**
     * What an action or a page form that ran to its end answers. One that
     * sent a danger notification caught a failure of its own and returned,
     * so it is never told as a success, whatever else it said beside it.
     *
     * @param  array<string, string>  $zones
     */
    protected function ran(Page|RelationManager $page, ?string $action, mixed $record, ?NotificationMailbox $mailbox, array $zones): SourceResult
    {
        $notifications = $this->notifications($mailbox);
        $uncertain = in_array('danger', array_column($notifications, 'status'), true);
        $message = 'The action ran, but it reported a problem. Some of its work may already be saved. Read the notifications and check the record before you try again, because running it twice could repeat the change.';

        // Reported, never followed: a redirect is where the panel would
        // have sent a person next.
        $redirect = $this->store->get($page, 'redirect');

        $answer = ['data' => array_filter([
            'action' => $action,
            'status' => $uncertain ? 'uncertain' : 'success',
            // Beside the text too: a client may show the agent only one of them.
            'message' => $uncertain ? $message : null,
            'record' => $record,
            'notifications' => $notifications,
            'redirect' => is_string($redirect) ? $redirect : null,
            'time_zones' => $zones,
        ], fn (mixed $value): bool => $value !== null && $value !== [])];

        return $uncertain ? SourceResult::uncertain($answer, $message) : SourceResult::ok($answer);
    }

    /**
     * The form arguments, keyed by field. Everything else the agent sent is
     * the record key or the package's own inputs, neither of which is the
     * form's.
     *
     * @return array<string, mixed>
     */
    protected function data(ToolCall $call, bool $recordless): array
    {
        $visible = $call->visibleArguments();

        // An action on a record leaves a field filled from the actor alone:
        // what allowed it was asked "may update", never "may reassign". Only
        // a record being made is filled with the actor.
        foreach ($recordless ? [] : $call->definition->input->fields as $field) {
            if ($field->filledFrom === 'auth' && in_array('filament:form', $field->origin, true)) {
                Arr::forget($visible, $field->path);
            }
        }

        /** @var array<string, mixed> $visible keys kept as they were */
        return $this->ofForm($visible, $call);
    }

    /**
     * The form's answers with what the agent sent for a field it is never
     * offered, which data() leaves out, so that it is refused by name.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function sent(array $data, ToolCall $call): array
    {
        return in_array('filament:data', $call->definition->input->get('data')->origin ?? [], true)
            ? $data
            : $this->ofForm($call->arguments, $call);
    }

    /**
     * The arguments that are for a field of the form, or a group of them.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function ofForm(array $arguments, ToolCall $call): array
    {
        $fields = [];

        foreach ($call->definition->input->fields as $field) {
            if (in_array('filament:form', $field->origin, true)) {
                $fields[explode('.', $field->path, 2)[0]] = true;
            }
        }

        return array_intersect_key($arguments, $fields);
    }

    /** Whether the field at a path is filled from the signed-in person, whatever an agent sends for it. */
    protected function filledFromAuth(ToolCall $call, string $path): bool
    {
        return $call->definition->input->get($path)?->filledFrom === 'auth'
            || in_array($path, $this->names($this->container->make('config')->get('mcp-bridge.security.fill_from_auth')), true);
    }

    /** @param array<string, mixed> $data */
    protected function call(Page|RelationManager $page, Action $action, ?Schema $schema, string $prefix, array $data, ToolCall $call, bool $preview): SourceResult
    {
        $called = false;

        // The one signal that the action ran to its end: dispatched after
        // its `after` hook, and never reached by a halt or a cancel. What
        // callMountedAction() returns is null for those and for success
        // alike.
        $made = null;
        $listener = function (mixed $fired) use (&$called, &$made, $action): void {
            if ($fired === $action) {
                $called = true;
                // Read now: the action lets go of its record once it unmounts.
                $made = $action->getRecord();
            }
        };

        // Where a release keeps no mailbox, notifications stay where it puts them.
        $mailbox = class_exists(NotificationMailbox::class) ? $this->container->make(NotificationMailbox::class) : null;
        $notifications = $mailbox === null ? null : $this->captureNotifications();
        $this->events->listen(ActionCalled::class, $listener);
        $files = [];

        try {
            $hasSchema = $schema !== null && $schema->getComponents() !== [];

            // What mountAction() does before a modal opens: the form's
            // defaults, and the hooks around them.
            if ($hasSchema) {
                $action->callBeforeFormFilled();
            }

            $action->mount(['form' => $schema, 'schema' => $schema]);

            if ($hasSchema) {
                $action->callAfterFormFilled();
            }

            if ($schema !== null) {
                $files = $preview ? [] : $this->files($call);
                $this->fill($page, $schema, $prefix, $data, $call, $files);
            }

            if ($call->asksOptions()) {
                return $this->answerChoices($schema, $prefix, $call);
            }

            $zones = $this->zones($schema, $prefix, in_array('filament:data', $call->definition->input->get('data')->origin ?? [], true) ? 'data.' : '');

            // What the modal tells the person before they agree, worked out
            // for this record and these answers. Filament's own defaults, the
            // action's label and "Are you sure?", say nothing the tool does not.
            if ($preview) {
                $text = fn (string|Htmlable|null $line): string => trim(strip_tags($line instanceof Htmlable ? $line->toHtml() : (string) $line));
                $description = $text($action->getModalDescription());

                return SourceResult::ok(array_filter([
                    'heading' => $action->hasCustomModalHeading() ? $text($action->getModalHeading()) : '',
                    'description' => $description === __('filament-actions::modal.confirmation') ? '' : $description,
                    'time_zones' => $zones,
                ], fn (string|array $value): bool => $value !== '' && $value !== []));
            }

            $page->callMountedAction();
        } catch (Halt|Cancel) {
            return $this->stopped($notifications);
        } catch (ValidationException $exception) {
            return $this->invalid($exception, $prefix, $schema, $call);
        } finally {
            $this->discard($files);
            $this->forget($listener, ActionCalled::class);

            if ($mailbox !== null) {
                $this->container->instance(NotificationMailbox::class, $mailbox);
            }
        }

        if (! $called) {
            return $this->stopped($notifications);
        }

        if ($action->getStatus() === ActionStatus::Failure) {
            return SourceResult::failed(409, [
                'message' => $this->withNotifications('The action reported that it failed.', $notifications),
            ], null, ['code' => 'MCP_BRIDGE_FILAMENT_FAILED']);
        }

        // A record the action made, such as a create's, is named so the
        // agent can read it next.
        return $this->ran($page, $action->getName(), $made instanceof Model && $made->wasRecentlyCreated ? $made->getKey() : null, $notifications, $zones);
    }

    /**
     * The zone each time field of the form read its answer in, for this
     * person and record, keyed as the agent sends it, a list's items as `*`.
     *
     * @return array<string, string>
     */
    protected function zones(?Schema $schema, string $prefix, string $keyedAs): array
    {
        $zones = [];
        $lists = [];

        foreach ($schema?->getFlatFields(withHidden: true) ?? [] as $component) {
            $path = (string) $component->getStatePath();
            $path = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;

            // An item's fields sit under its key, which an agent never sees.
            foreach ($lists as $list) {
                if (str_starts_with($path, "{$list}.")) {
                    $path = "{$list}.*.".(explode('.', substr($path, strlen($list) + 1), 2)[1] ?? '');
                }
            }

            if ($component instanceof Repeater) {
                $lists[] = $path;
            } elseif ($component instanceof DateTimePicker && $component->hasTime()) {
                try {
                    $zones[$keyedAs.$path] = $component->getTimezone();
                } catch (Throwable) {
                    // A zone the application cannot work out is not named.
                }
            }
        }

        return $zones;
    }

    /**
     * Notifications sent during the call, read rather than queued in the
     * session's mailbox for a browser that will never ask for them, which
     * an MCP request without a session cannot hold anyway.
     */
    protected function captureNotifications(): NotificationMailbox
    {
        $mailbox = new class extends NotificationMailbox
        {
            /** @var list<array<array-key, mixed>> */
            public array $captured = [];

            /** @param array<array-key, mixed> $notification */
            public function push(array $notification): void
            {
                $this->captured[] = $notification;
            }
        };

        $this->container->instance(NotificationMailbox::class, $mailbox);

        return $mailbox;
    }

    /** @return list<array{title?: string, body?: string, status?: string}> */
    protected function notifications(?NotificationMailbox $mailbox): array
    {
        $captured = $mailbox !== null && property_exists($mailbox, 'captured') && is_array($mailbox->captured) ? $mailbox->captured : [];
        $read = [];

        foreach ($captured as $notification) {
            if (! is_array($notification)) {
                continue;
            }

            $entry = [];

            foreach (['title', 'body', 'status'] as $part) {
                $value = $notification[$part] ?? null;
                $text = is_string($value) || $value instanceof Stringable ? trim(strip_tags((string) $value)) : '';

                if ($text !== '') {
                    $entry[$part] = $text;
                }
            }

            if ($entry !== []) {
                $read[] = $entry;
            }
        }

        return $read;
    }

    protected function withNotifications(string $message, ?NotificationMailbox $mailbox): string
    {
        $lines = array_map(
            fn (array $notification): string => trim(($notification['title'] ?? '').' '.($notification['body'] ?? '')),
            $this->notifications($mailbox),
        );

        return trim($message.' '.implode(' ', array_filter($lines)));
    }

    protected function stopped(?NotificationMailbox $mailbox): SourceResult
    {
        return SourceResult::failed(409, [
            'message' => $this->withNotifications(
                'The action stopped before it finished. Anything it wrote before stopping stays written unless the action runs in a database transaction.',
                $mailbox,
            ),
        ], null, ['code' => 'MCP_BRIDGE_FILAMENT_STOPPED']);
    }

    /**
     * Only this call's listener. The dispatcher can forget an event's
     * listeners only all at once, and the application's own are among them,
     * so the rest are put back as they were registered.
     */
    protected function forget(Closure $listener, string $event): void
    {
        if (! method_exists($this->events, 'getRawListeners')) {
            return;
        }

        $registered = $this->events->getRawListeners()[$event] ?? [];

        $this->events->forget($event);

        foreach (is_array($registered) ? $registered : [] as $kept) {
            if ($kept !== $listener && (is_string($kept) || is_array($kept) || $kept instanceof Closure)) {
                $this->events->listen($event, $kept);
            }
        }
    }

    /**
     * The agent's answers, given to the form as it opened, and every field
     * it was not sent left alone. Filling the whole form again would
     * hydrate each field a second time: formatStateUsing() would format what
     * it has formatted already, and a relationship would load its saved
     * choices over the ones just answered.
     *
     * A file field nobody sent a file for is nobody's answer: whatever a hook
     * makes of it meanwhile, it goes into the save as the form first held it.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, list<TemporaryUploadedFile>>  $files  what was sent for each file field, by its path
     */
    protected function fill(Page|RelationManager $livewire, Schema $schema, string $prefix, array $data, ToolCall $call, array $files = []): void
    {
        $kept = [];

        foreach ($schema->getFlatFields(withHidden: true) as $component) {
            if ($this->holdsFile($component)) {
                $kept[(string) $component->getStatePath()] = $component->getRawState();
            }
        }

        $state = $schema->getRawState();
        $held = [$state instanceof Arrayable ? $state->toArray() : $state];
        $open = array_keys(array_filter($this->answerable($schema, $prefix), $this->isFillable(...)));
        $sent = $this->sent($data, $call);

        // An upload's id is never a field's value: a file field saves any
        // text it holds as the path of a file. Nothing sent for one is no
        // answer either, so an empty input never drops the file there is.
        foreach ($this->filePaths($call) as $path) {
            Arr::forget($data, $path);

            if (isset($files[$path])) {
                Arr::set($data, $path, $files[$path]);
            } elseif (in_array(Arr::get($sent, $path), [null, '', []], true)) {
                Arr::forget($sent, $path);
            }
        }

        $this->answer($livewire, $schema, $prefix, $data, $held);

        // One filled from the signed-in person is this package's own answer.
        $this->refuseAnswers($prefix, array_filter(
            $this->unanswerable($schema, $prefix, $sent, $held, $open),
            fn (int|string $path): bool => ! $this->filledFromAuth($call, (string) $path),
            ARRAY_FILTER_USE_KEY,
        ));

        $received = array_map(fn (string $path): string => $prefix.$path, array_keys($files));

        // The list around a file first, whose items the next ones are in.
        foreach (array_diff_key($kept, array_flip($received)) as $path => $state) {
            $component = $livewire;
            data_set($component, $path, $state);
        }

        $this->leaveFiles($schema, $received);
    }

    /**
     * Keeps each file field, and each list holding one, from saving anything
     * of its own: a media library field writes through its relationship, not
     * the form's data, and drops every file its state does not name. Only a
     * field that was sent a file saves as it does for a person.
     *
     * @param  list<string>  $received  the state paths of the fields that were sent one
     */
    protected function leaveFiles(Schema $schema, array $received): void
    {
        foreach ($schema->getComponents(withActions: false, withHidden: true) as $component) {
            $isLeft = $component instanceof FormField && $this->holdsFile($component) && ! in_array($component->getStatePath(), $received, true);

            if ($isLeft) {
                $component->saveRelationshipsUsing(null)->saveRelationshipsBeforeChildrenUsing(null);
            }

            if ($isLeft && $component instanceof BaseFileUpload) {
                $component->reorderUploadedFilesUsing(null);
            }

            foreach ($component instanceof Component ? $component->getChildSchemas(withHidden: true) : [] as $child) {
                $this->leaveFiles($child, $received);
            }
        }
    }

    /**
     * The fields of the form an agent sends files for, by path, a field of
     * several named as the field and not as its files.
     *
     * @return list<string>
     */
    protected function filePaths(ToolCall $call): array
    {
        return array_map(Field::unstarred(...), array_keys(Uploads::fields($call->definition->input)));
    }

    /**
     * The files a call sends, by the path of the field each is for, handed to
     * Livewire the way a browser's upload reaches it: checked by its rules
     * and put on its temporary disk, where Filament looks for one.
     *
     * @return array<string, list<TemporaryUploadedFile>>
     *
     * @throws ValidationException
     */
    protected function files(ToolCall $call): array
    {
        if ($call->asksOptions()) {
            return [];
        }

        $claimed = $this->uploads->claimed($call);
        $errors = [];

        foreach ($claimed as $path => $file) {
            $errors = [...$errors, ...array_filter([$path => Validator::make(['file' => $file], ['file' => FileUploadConfiguration::rules()])->errors()->get('file')])];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $files = [];

        foreach ($this->filePaths($call) as $field) {
            foreach ($claimed as $path => $file) {
                if ($path === $field || str_starts_with($path, "{$field}.")) {
                    $files[$field][] = $this->asLivewires($file);
                }
            }
        }

        return $files;
    }

    protected function asLivewires(UploadedFile $file): TemporaryUploadedFile
    {
        // Its disk, made ready first, as Livewire does for a test.
        FileUploadConfiguration::storage();
        $path = FileUploadConfiguration::storeTemporaryFile($file, FileUploadConfiguration::disk());

        if (! is_string($path)) {
            throw new RuntimeException('The disk of Livewire\'s temporary uploads could not store the file.');
        }

        $made = TemporaryUploadedFile::createFromLivewire(basename($path));

        return $made instanceof TemporaryUploadedFile ? $made : throw new LogicException('Livewire made something other than its own temporary file.');
    }

    /**
     * Livewire's copies, gone with the call that made them: Filament deletes
     * one it stored, and leaves what Livewire wrote beside it, and all of it
     * when the save failed. The staged file stays, for the call to be made
     * again.
     *
     * @param  array<string, list<TemporaryUploadedFile>>  $files
     */
    protected function discard(array $files): void
    {
        $disk = FileUploadConfiguration::disk();
        $directory = FileUploadConfiguration::directory();

        foreach (Arr::flatten($files) as $file) {
            if ($file instanceof TemporaryUploadedFile && is_string($disk) && is_string($directory)) {
                Storage::disk($disk)->delete(["{$directory}/{$file->getFilename()}", "{$directory}/{$file->getFilename()}.json"]);
            }
        }
    }

    /**
     * What was sent that no agent fills, and why, by path. Filament would
     * save it, or drop it while the call said it saved: one the form does
     * not have, a Hidden one, whose value is the form's own, one the form
     * does not show, and one it disables, which nobody changes in the panel.
     * One that is sent as it was changes nothing, so a record that was read
     * can be sent back. Asked once the answers are given, since one of them
     * can show a field or disable it.
     *
     * @param  array<array-key, mixed>  $sent
     * @param  array<array-key, mixed>  $before  what was there: the form's state, or each item of the list
     * @param  list<int|string>|null  $open  the fields a person could fill before the answers; null for an item of a list, which is new
     * @return array<string, string>
     */
    protected function unanswerable(Schema $schema, string $prefix, array $sent, array $before, ?array $open = null): array
    {
        $fields = $this->answerable($schema, $prefix);
        $refused = [];

        foreach ($this->answers($fields, $sent) as $path => $value) {
            $field = $fields[$path] ?? null;
            $hidden = $field !== null && ! $field instanceof Hidden && ! $this->isShown($field);

            if ($field !== null && ($this->isFillable($field) || match (true) {
                // Saved as the form holds it, such as a total it works out.
                ! $hidden && $field->isDehydrated() => $this->hadBefore($before, $field, $value, (string) $path),
                // A new item loses what it does not save, unless it is an old one, sent back whole.
                $open === null => $this->isNothing($value) || array_filter($before, fn (mixed $one): bool => $this->isSame($one, $sent)) !== [],
                // One of these answers closed it, so what it held is about to be lost.
                default => $this->hadBefore($before, $field, $value, (string) $path, orNothing: true) && ($this->isNothing($value) || ! in_array($path, $open, true)),
            })) {
                continue;
            }

            $refused[$path] = match (true) {
                $hidden => "This form does not show [{$path}] for these answers, so it would not be saved; send the answer that shows it as well, or leave it out.",
                $field === null || $field instanceof Hidden => "This form has no [{$path}] field an agent can fill.",
                default => "[{$path}] is disabled in this form, so it cannot be changed here; leave it out.",
            };
        }

        return $refused;
    }

    /** @param array<string, string> $refused why, by path */
    protected function refuseAnswers(string $prefix, array $refused): void
    {
        $errors = [];

        foreach ($refused as $path => $why) {
            $errors[$prefix.$path] = [$why];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Sets every answer first, so a condition or a hook that reads a later
     * one finds it, then each again in the form's order, its
     * afterStateUpdated fired before the next. A live field that resets a
     * later one therefore resets it before the later answer is given, not
     * after.
     *
     * An answer the form holds already is no change, and a browser sends
     * none: its hook, such as one that clears what depends on it, stays
     * quiet. What an agent does not fill is not given again, so what a hook
     * works out for it stands.
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<array-key, mixed>  $held  what was there before: the form's state, or each item of the list
     * @param  bool  $typed  whether the hooks fire, or the answers are only set
     * @param  bool  $isItem  whether this is an item of a list, which is new and so answered whole
     */
    protected function answer(Page|RelationManager $livewire, Schema $schema, string $prefix, array $data, array $held, bool $typed = true, bool $isItem = false): void
    {
        foreach ($typed ? [false, true] : [false] as $fires) {
            $given = [];

            do {
                $before = count($given);
                $fields = $this->answerable($schema, $prefix);

                foreach (array_diff_key(array_intersect_key($this->answers($fields, $data), $fields), $given) as $path => $value) {
                    $field = $fields[$path];

                    if ($fires && ! $this->isFillable($field)) {
                        continue;
                    }

                    $given[$path] = true;

                    if (! $isItem && $this->isSame($field->getRawState(), $this->keyed($field, $value)) && $this->hadBefore($held, $field, $value, (string) $path)) {
                        continue;
                    }

                    if ($field instanceof Repeater || $field instanceof BlockList) {
                        $this->answerItems($livewire, $field, $value, array_map(fn (mixed $one): mixed => is_array($one) ? Arr::get($one, $path) : null, $held), $fires);
                    } elseif ($field instanceof BaseFileUpload) {
                        // Added to the files a field of several held, which the
                        // agent is not shown, and in place of the one of any
                        // other. Each keeps its key: a media library field
                        // deletes the saved file whose key is not there.
                        $files = $field->isMultiple() && is_array($held[0] ?? null) ? Arr::wrap(Arr::get($held[0], $path)) : [];

                        foreach (Arr::wrap($value) as $file) {
                            $files[(string) Str::uuid()] = $file;
                        }

                        $field->rawState($files);
                    } elseif (is_array($value)) {
                        $field->state($value);
                    } else {
                        // As it was sent, for the form's own validation to judge.
                        $field->rawState($value);
                    }

                    if ($fires) {
                        $livewire->updatedInteractsWithSchemas($prefix.$path);
                    }
                }

                // Built again for these answers, as each request of a browser
                // builds it, and asked again: an answer or its hook can bring
                // the field of another one into the form.
                if (count($given) > $before) {
                    $schema->clearCachedChildSchemas();
                }
            } while (count($given) > $before);
        }
    }

    /**
     * A list's items, each added as its button adds one, with the defaults
     * of the item's fields, and then answered field by field. The list is
     * replaced whole, since its items carry no key an agent could name, so
     * what an agent cannot fill in one is taken only as an item had it
     * before: refused, it would be lost from every item sent back.
     *
     * @param  array<array-key, mixed>  $held  the lists that were there before
     */
    protected function answerItems(Page|RelationManager $livewire, Repeater|BlockList $list, mixed $value, array $held, bool $fires): void
    {
        $refuse = fn (string $why): never => throw ValidationException::withMessages([(string) $list->getStatePath() => ["[{$list->getName()}] {$why}"]]);

        // Rows of the database: replacing them would delete each one, with
        // its key and what the form does not show of it, and make another.
        if ($list instanceof Repeater && $list->hasRelationship() && $list->getCachedExistingRecords()->isNotEmpty()) {
            $refuse("lists saved records, which carry no key here, so a list sent would delete them and make new ones; leave [{$list->getName()}] out.");
        }

        $items = [];
        $answers = [];

        foreach (Arr::wrap($this->keyed($list, Arr::wrap($value))) as $item) {
            $answer = $list instanceof BlockList && is_array($item) ? $item['data'] ?? [] : $item;

            if (! is_array($item) || ! is_array($answer)) {
                $refuse($list instanceof BlockList ? 'takes a list of blocks, each an object with its type and its data.' : 'takes a list of objects, each keyed by field.');
            }

            $key = $list->generateUuid() ?? count($items);
            $items[$key] = $item;
            $answers[$key] = $answer;
        }

        $list->rawState($items);
        $schemas = $list->getItems();

        if ($list instanceof BlockList && array_diff_key($items, $schemas) !== []) {
            $refuse('offers the blocks: '.implode(', ', array_map(fn (Block $block): string => $block->getName(), $list->getBlocks())).'.');
        }

        $before = [];

        foreach ($held as $one) {
            foreach (is_array($one) ? $one : [] as $item) {
                $before[] = $list instanceof BlockList && is_array($item) ? $item['data'] ?? null : $item;
            }
        }

        foreach ($schemas as $key => $schema) {
            $prefix = $schema->getStatePath().'.';
            $answer = $answers[$key];
            $schema->fill();
            $this->answer($livewire, $schema, $prefix, $answer, $before, false, true);

            $this->refuseAnswers($prefix, $this->unanswerable($schema, $prefix, $answer, $before));

            if ($fires) {
                $this->answer($livewire, $schema, $prefix, $answer, $before, true, true);
            }
        }
    }

    /**
     * The items of a list of single values as the form holds them, each keyed
     * by its field. One can be sent as it is read, or keyed already, as the
     * tool describes an item. Anything else is as it was sent.
     */
    protected function keyed(FormField $field, mixed $value): mixed
    {
        $only = $field instanceof Repeater ? $field->getSimpleField()?->getName() : null;

        return $only === null || ! is_array($value) ? $value : array_map(
            fn (mixed $item): mixed => is_array($item) && array_keys($item) === [$only] ? $item : [$only => $item],
            $value,
        );
    }

    /**
     * Whether what was there, such as an item of the list, had the value
     * that is sent back at a path.
     *
     * @param  array<array-key, mixed>  $before
     * @param  bool  $orNothing  whether one without the path had null there
     */
    protected function hadBefore(array $before, FormField $field, mixed $sent, string $path, bool $orNothing = false): bool
    {
        $sent = $this->keyed($field, $sent);

        foreach ($before as $one) {
            if (is_array($one) && ($orNothing || Arr::has($one, $path)) && $this->isSame(Arr::get($one, $path), $sent)) {
                return true;
            }
        }

        return false;
    }

    /** Whether a value is what a form holds for a field nobody filled, or for a group of them. */
    protected function isNothing(mixed $value): bool
    {
        return is_array($value)
            ? array_filter($value, fn (mixed $one): bool => ! $this->isNothing($one)) === []
            : in_array($value, [null, '', false], true);
    }

    /**
     * Whether a value sent is the one that is held. A form holds a number as
     * text or with its decimals, a toggle that is off as nothing, a list's
     * items under keys of its own, and every field of an item, those nobody
     * filled included.
     */
    protected function isSame(mixed $held, mixed $sent): bool
    {
        $held = $held instanceof BackedEnum ? $held->value : $held;

        if (is_array($held) && is_array($sent)) {
            $isList = array_is_list($sent);
            $held = $isList ? array_values($held) : $held;

            foreach (array_keys($held + $sent) as $key) {
                $isBoth = array_key_exists($key, $held) && array_key_exists($key, $sent);

                if ($isBoth ? ! $this->isSame($held[$key], $sent[$key]) : ($isList || ! $this->isNothing($held[$key] ?? $sent[$key] ?? null))) {
                    return false;
                }
            }

            return true;
        }

        if (is_bool($held) || is_bool($sent)) {
            return ($held === null || is_scalar($held)) && ($sent === null || is_scalar($sent)) && (bool) $held === (bool) $sent;
        }

        return $held === $sent
            || (is_scalar($held) && is_scalar($sent) && (string) $held === (string) $sent)
            // Only a number sent as one: `007` typed for `7` is another text.
            || (is_numeric($held) && (is_int($sent) || is_float($sent)) && (float) $held === (float) $sent);
    }

    /**
     * The form's fields an answer can be for, by path. A list's items are
     * its answer, so nothing inside one is named here. Of two fields that
     * share a path, each shown for some answers, the one shown is meant.
     * Walked rather than read from getFlatFields(), which keeps the list it
     * made before the first answer.
     *
     * @return array<string, FormField>
     */
    protected function answerable(Schema $schema, string $prefix): array
    {
        $fields = [];

        foreach ($schema->getComponents(withActions: false, withHidden: true) as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            $path = (string) $component->getStatePath();
            $found = $component instanceof FormField ? [str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path => $component] : [];

            foreach ($component instanceof Repeater || $component instanceof BlockList ? [] : $component->getChildSchemas(withHidden: true) as $child) {
                $found += $this->answerable($child, $prefix);
            }

            foreach ($found as $name => $field) {
                if (! isset($fields[$name]) || ! $this->isShown($fields[$name])) {
                    $fields[$name] = $field;
                }
            }
        }

        return $fields;
    }

    /** Whether a person could fill the field in the form as it stands. */
    protected function isFillable(FormField $field): bool
    {
        return ! $field instanceof Hidden && $this->isShown($field) && ! $field->isDisabled();
    }

    /**
     * Whether the form shows a field: Filament asks a component about itself
     * alone, and a layout around it can be what is hidden. Not past the list
     * an item belongs to, which is an answer of its own.
     */
    protected function isShown(FormField $field): bool
    {
        for ($node = $field; $node !== null && ($node === $field || ! ($node instanceof Repeater || $node instanceof BlockList)); $node = $node->getContainer()->getParentComponent()) {
            if ($node->isHidden() || $node->getContainer()->isHidden()) {
                return false;
            }
        }

        return true;
    }

    /**
     * What was sent, by the path of the field it is for and in the form's
     * order. A group of fields is opened, at every level, so the ones not
     * sent keep what the form holds; the answer to one field, such as a
     * list, is never opened.
     *
     * @param  array<string, FormField>  $fields
     * @param  array<array-key, mixed>  $data
     * @return array<string, mixed>
     */
    protected function answers(array $fields, array $data, string $at = ''): array
    {
        $answers = [];

        foreach ($data as $name => $value) {
            // A dot in a name is not a way into a group: what is withheld or
            // secret is looked for level by level.
            $path = $at.str_replace('.', '\\.', (string) $name);
            $group = ! isset($fields[$path]) || array_filter(array_keys($fields), fn (int|string $field): bool => str_starts_with((string) $field, "{$path}.")) !== [];

            if ($group && is_array($value) && ($value === [] || ! array_is_list($value))) {
                $answers += $this->answers($fields, $value, "{$path}.");
            } else {
                $answers[$path] = $value;
            }
        }

        return array_replace(array_intersect_key($fields, $answers), $answers);
    }

    /**
     * Filament's validation, under the names the tool takes. A field whose
     * choices depend on the other answers says which it offers for them, so
     * the agent can choose rather than guess again.
     */
    protected function invalid(ValidationException $exception, string $prefix, ?Schema $schema, ToolCall $call): SourceResult
    {
        $errors = [];
        $perRecord = in_array('filament:data', $call->definition->input->get('data')->origin ?? [], true);
        $state = $schema?->getRawState();
        $fields = $schema === null ? [] : $this->answerable($schema, $prefix);

        foreach ($exception->errors() as $path => $messages) {
            $name = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path;
            // A form built per record takes its answers under `data`.
            $sent = ($perRecord && $name !== $path ? 'data.' : '').$this->placed($name, $state);
            // One nobody can fill now offers nothing to choose.
            $isClosed = isset($fields[$name]) && ! $this->isFillable($fields[$name]);
            $choices = $schema === null || $isClosed ? null : $this->choices($schema, $prefix, $name, $perRecord, records: $this->offers($call, $sent));

            if (is_array($messages) && $choices !== null && $choices !== []) {
                $shown = array_map(fn (array $choice): string => $choice['label'] === '' || $choice['label'] === $choice['value'] ? $choice['value'] : "{$choice['value']} ({$choice['label']})", array_slice($choices, 0, 50));
                $messages = [...$messages, 'For the answers given it offers: '.implode(', ', $shown).(count($choices) > 50 ? ', and '.(count($choices) - 50).' more.' : '.')];
            }

            // The form's words can name a field by its state path as well.
            $errors[$sent] = is_array($messages) ? array_map(fn (mixed $message): mixed => is_string($message) ? $this->placed($message, $state) : $message, $messages) : $messages;
        }

        return self::refusedInputs($errors);
    }

    /**
     * A path, or words that hold one, with each item of a list named by its
     * place, `lines.1.price`, as the agent sent it rather than by the key
     * Filament gives the item.
     */
    protected function placed(string $text, mixed $state): string
    {
        return (string) preg_replace_callback(
            '/[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}/',
            fn (array $key): string => $this->place($key[0], $state) ?? $key[0],
            $text,
        );
    }

    /** The place of the item a list holds under a key, wherever in the form the list is. */
    protected function place(string $key, mixed $state): ?string
    {
        if (! is_array($state)) {
            return null;
        }

        $place = array_search($key, array_keys($state), true);

        if ($place !== false) {
            return (string) $place;
        }

        foreach ($state as $value) {
            $place = $this->place($key, $value);

            if ($place !== null) {
                return $place;
            }
        }

        return null;
    }

    /**
     * The resource whose records a relation manager or a page that manages
     * related records shows, for an entry's page and relationship as
     * `<page>:<relationship>:<action>` gives them: the one it names, or else
     * the panel's resource for the relationship's model, as a person sees
     * those records there.
     */
    public static function relatedResource(string $resource, string $page, ?string $relation, ?Panel $panel): ?string
    {
        if (! is_subclass_of($resource, Resource::class)) {
            return null;
        }

        $class = $relation !== null && $relation !== 'table' ? self::relationManager($resource, $relation) : self::pageClass($resource, $page);

        if ($class === null || (! is_subclass_of($class, RelationManager::class) && ! is_subclass_of($class, ManageRelatedRecords::class))) {
            return null;
        }

        try {
            $related = $class::getRelatedResource() ?? (new ($resource::getModel()))->{$class::getRelationshipName()}();
        } catch (Throwable) {
            return null;
        }

        return $related instanceof Relation ? $panel?->getModelResource($related->getRelated()) : (is_string($related) ? $related : null);
    }

    /**
     * The relation manager registered on the resource for a relationship,
     * by the name Filament gives it, inside a group or configured with
     * make() alike.
     *
     * @param  class-string<resource>  $resource
     * @return class-string<RelationManager>|null
     */
    public static function relationManager(string $resource, string $relationship): ?string
    {
        $manager = self::relationManagers($resource)[$relationship] ?? null;

        return $manager === null ? null : self::managerClass($manager);
    }

    /**
     * The relation managers the resource registers, by relationship.
     *
     * @param  class-string<resource>  $resource
     * @return array<string, class-string<RelationManager>|RelationManagerConfiguration>
     */
    public static function relationManagers(string $resource): array
    {
        return self::byRelationship($resource::getRelations());
    }

    /**
     * Relation managers as a resource or a page lists them, each group
     * opened, by relationship. A relationship two of them show is the first
     * one's, since an entry names no more than the relationship.
     *
     * @param  array<mixed>  $entries
     * @return array<string, class-string<RelationManager>|RelationManagerConfiguration>
     */
    protected static function byRelationship(array $entries): array
    {
        $managers = [];

        foreach ($entries as $entry) {
            foreach ($entry instanceof RelationGroup ? $entry->getManagers() : [$entry] as $manager) {
                if ($manager instanceof RelationManagerConfiguration || (is_string($manager) && is_subclass_of($manager, RelationManager::class))) {
                    $managers[self::managerClass($manager)::getRelationshipName()] ??= $manager;
                }
            }
        }

        return $managers;
    }

    /**
     * @param  class-string<RelationManager>|RelationManagerConfiguration  $manager
     * @return class-string<RelationManager>
     */
    public static function managerClass(string|RelationManagerConfiguration $manager): string
    {
        return $manager instanceof RelationManagerConfiguration ? $manager->relationManager : $manager;
    }

    /** The name a tool gives the key of one of a relationship's records: `note_id` for `notes`. */
    public static function relatedKeyName(string $relationship, Model $related): string
    {
        return Str::snake(Str::singular($relationship)).'_'.$related->getKeyName();
    }

    /**
     * What Livewire does to a component it mounts, short of rendering it:
     * boot, mount(), the page's own access check.
     *
     * @param  class-string<Page>  $class
     * @param  array<string, mixed>  $parameters
     */
    protected function mount(string $class, array $parameters): Page|SourceResult
    {
        $page = $this->livewire->new($class);

        if (! $page instanceof Page) {
            return SourceResult::failed(500, ['message' => "[{$class}] is not a resource page."]);
        }

        try {
            trigger('mount', $page, $parameters, null, null, []);
        } catch (ModelNotFoundException) {
            return self::notFound();
        } catch (HttpExceptionInterface $exception) {
            return match ($exception->getStatusCode()) {
                403 => SourceResult::failed(403, ['message' => 'This user may not open this page of the resource. Do not retry.']),
                404 => self::notFound(),
                default => throw $exception,
            };
        }

        // A nested resource's page with no parent would show every parent's records.
        if ($page::getResource()::getParentResourceRegistration() !== null && $page->getParentRecord() === null) {
            return self::notFound();
        }

        return $page;
    }

    /**
     * Runs the work with the parents a call names where Filament looks for
     * them: the pages of a nested resource, and the links they make, read
     * their parents' keys from the route of the request. A route of its own,
     * because the parameters of the one that brought the call are the
     * application's, and may go by the same names.
     *
     * @template TReturn
     *
     * @param  class-string<resource>  $resource
     * @param  Closure(): TReturn  $work
     * @return TReturn
     */
    public function underParents(string $resource, ToolCall $call, Closure $work): mixed
    {
        $parents = self::parents($resource);

        if ($parents === []) {
            return $work();
        }

        $request = Request::createFrom($this->container->make('request'));
        $route = (new Route('GET', '/', fn (): null => null))->bind($request);

        foreach ($parents as $parent) {
            $key = $call->argument($parent['input']);
            $route->setParameter($parent['parameter'], is_int($key) || is_string($key) ? (string) $key : null);
        }

        $request->setRouteResolver(fn (): Route => $route);
        $this->container->instance('originalRequest', $request);

        try {
            return $work();
        } finally {
            $this->container->forgetInstance('originalRequest');
        }
    }

    /**
     * The resources a nested resource is found under, outermost first, each
     * with the parameter its pages have it by in their URL and the input a
     * call names it by: `project` and `project_id`, for the project of a task.
     *
     * @param  class-string<resource>  $resource
     * @return list<array{input: string, parameter: string, resource: class-string<resource>, child: class-string<resource>}>
     */
    public static function parents(string $resource): array
    {
        $registration = $resource::getParentResourceRegistration();
        $parent = $registration?->getParentResource() ?? '';

        if ($registration === null || ! is_subclass_of($parent, Resource::class)) {
            return [];
        }

        $parameter = $registration->getParentRouteParameterName();

        return [...self::parents($parent), [
            'input' => $parameter.'_'.FilamentExecutor::keyName($parent),
            'parameter' => $parameter,
            'resource' => $parent,
            'child' => $resource,
        ]];
    }

    /**
     * A record with nothing set of the resource a nested one is found under,
     * for a page that is read and not mounted: what reads the parent as the
     * page is built finds one, as an edit page finds a record. Null for a
     * resource nested under none.
     *
     * @param  class-string<resource>  $resource
     */
    public static function blankParent(string $resource): ?Model
    {
        $parent = Arr::last(self::parents($resource))['resource'] ?? null;

        return $parent === null ? null : new ($parent::getModel());
    }

    /**
     * A page of the resource, or a relation manager on one, not mounted, to
     * read what it is made of.
     *
     * @param  class-string  $class
     */
    public function unmounted(string $class): mixed
    {
        $livewire = $this->livewire->new($class);

        $resource = $livewire instanceof Page ? $livewire::getResource() : '';

        if ($livewire instanceof Page && is_subclass_of($resource, Resource::class)) {
            $livewire->parentRecord = self::blankParent($resource);
        }

        return $livewire;
    }

    /**
     * The query the resource's list page runs for its table, mounted for the
     * actor: the page's own getTableQuery(), which it may override, with
     * every modifyQueryUsing() scope and the default tab applied. That is
     * what decides which records the panel shows this person, and the
     * resource's getEloquentQuery() alone is only where it starts.
     *
     * @param  class-string<resource>  $resource
     * @return Builder<Model>|SourceResult
     */
    public function tableQuery(string $resource): Builder|SourceResult
    {
        return $this->onTablePage($resource, function (Page $page): Builder|SourceResult {
            $query = $page instanceof HasTable ? $page->getTable()->getQuery() : null;

            return $query instanceof Builder ? $query : $this->tableless();
        });
    }

    /**
     * What a list answers from: the query with the table's search, sort, tab
     * and filters set from the call, over the defaults the page mounted
     * with, so a filter or a sort means what it means on the page, and the
     * table itself, which says what it shows this person.
     *
     * @param  class-string<resource>  $resource
     * @return array{query: Builder<Model>, table: Table}|SourceResult
     */
    public function tableList(string $resource, ToolCall $call): array|SourceResult
    {
        return $this->onTablePage($resource, function (Page $page) use ($call): array|SourceResult {
            if (! $page instanceof ListRecords) {
                return SourceResult::failed(500, ['message' => 'The resource\'s index page is not a list page whose table a list can be narrowed through.']);
            }

            return $this->narrowed($page, $call);
        });
    }

    /**
     * What a list of one record's related records answers from: the owner
     * found through its resource, its page and the relation manager on it,
     * or the page that manages the records, opened as the actor, and then
     * that table narrowed as a list page's is.
     *
     * @param  class-string<resource>  $resource
     * @return array{query: Builder<Model>, table: Table, livewire: RelationManager|ManageRelatedRecords}|SourceResult
     */
    public function relatedList(FilamentRelationTarget $target, string $resource, ToolCall $call): array|SourceResult
    {
        $unsupported = $this->unsupported();

        if ($unsupported !== null) {
            return SourceResult::failed(500, [
                'message' => "These related records cannot be read here: {$unsupported}, which reading them relies on.",
            ], null, ['code' => 'MCP_BRIDGE_SERVER_ERROR']);
        }

        $class = self::pageClass($resource, $target->page);

        if ($class === null) {
            return SourceResult::failed(500, ['message' => "The resource no longer has the [{$target->page}] page these records were on."]);
        }

        $key = $call->argument(FilamentExecutor::keyName($resource));

        // Through the resource's own query first, as an action finds it.
        if ((! is_int($key) && ! is_string($key)) || self::record($resource, $key) === null) {
            return self::notFound();
        }

        $previousRedirector = $this->container->make('redirect');

        try {
            $livewire = $target->relation === 'table'
                ? $this->mount($class, ['record' => $key])
                : $this->mountRelation($resource, $class, $target->relation, $key);

            if ($livewire instanceof SourceResult) {
                return $livewire;
            }

            if (! $livewire instanceof RelationManager && ! $livewire instanceof ManageRelatedRecords) {
                return SourceResult::failed(500, ['message' => "The [{$target->page}] page no longer manages related records."]);
            }

            $list = $this->narrowed($livewire, $call);

            if ($list instanceof SourceResult) {
                return $list;
            }

            if ($list['table']->hasPivotRecordKeys()) {
                $keyed = (new ReflectionMethod($livewire, 'applyPivotRecordKeyToTableQuery'))->invoke($livewire, $list['query']);
                $list['query'] = $keyed instanceof Builder ? $keyed : $list['query'];
            }

            return [...$list, 'livewire' => $livewire];
        } finally {
            $this->container->instance('redirect', $previousRedirector);
        }
    }

    /**
     * A page of a relationship's records as its table shows them: each with
     * the link that relates it, where a table of links has one, and less the
     * attributes the link's own model hides.
     *
     * @param  LengthAwarePaginator<int, Model>  $records
     */
    public function withPivots(RelationManager|ManageRelatedRecords $livewire, LengthAwarePaginator $records): void
    {
        (new ReflectionMethod($livewire, 'hydratePivotRelationForTableRecords'))->invoke($livewire, $records);
    }

    /** @return array{query: Builder<Model>, table: Table}|SourceResult */
    protected function narrowed(ListRecords|RelationManager|ManageRelatedRecords $livewire, ToolCall $call): array|SourceResult
    {
        $refused = $this->narrow($livewire, $call);

        if ($refused !== null) {
            return $refused;
        }

        $query = $livewire->getFilteredSortedTableQuery();

        return $query instanceof Builder ? ['query' => $query, 'table' => $livewire->getTable()] : $this->tableless();
    }

    /**
     * The page that shows one of the resource's records, opened as the
     * actor, so that asking what it shows asks the closures what they would
     * be asked in the panel: the view page for an infolist, and otherwise
     * the list page, whose table shows the record as a row and opens its
     * infolist in a modal.
     *
     * @param  class-string<resource>  $resource
     */
    public function recordPage(string $resource, Model $record, bool $infolist): ListRecords|ViewRecord|SourceResult
    {
        $class = $infolist ? self::pageClass($resource, 'view') : null;
        $class = $class !== null && is_subclass_of($class, ViewRecord::class) ? $class : self::pageClass($resource, 'table');

        if ($class === null || (! is_subclass_of($class, ViewRecord::class) && ! is_subclass_of($class, ListRecords::class))) {
            return new ListRecords;
        }

        $previousRedirector = $this->container->make('redirect');

        try {
            $page = $this->mount($class, is_subclass_of($class, ViewRecord::class) ? ['record' => $record->getAttribute(FilamentExecutor::keyName($resource))] : []);
        } catch (AuthorizationException) {
            return SourceResult::failed(403, ['message' => 'This user may not open this page of the resource. Do not retry.']);
        } finally {
            $this->container->instance('redirect', $previousRedirector);
        }

        return $page instanceof ListRecords || $page instanceof ViewRecord || $page instanceof SourceResult
            ? $page
            : SourceResult::failed(500, ['message' => "[{$class}] is not a resource page."]);
    }

    /**
     * Runs the work on the resource's list page, mounted for the actor.
     *
     * @template TReturn
     *
     * @param  class-string<resource>  $resource
     * @param  Closure(Page): TReturn  $work
     * @return TReturn|SourceResult
     */
    protected function onTablePage(string $resource, Closure $work): mixed
    {
        $class = self::pageClass($resource, 'table');

        if ($class === null) {
            return SourceResult::failed(500, ['message' => 'The resource no longer has the list page whose table decides which records it shows.']);
        }

        $previousRedirector = $this->container->make('redirect');

        try {
            $page = $this->mount($class, []);

            return $page instanceof SourceResult ? $page : $work($page);
        } finally {
            $this->container->instance('redirect', $previousRedirector);
        }
    }

    protected function tableless(): SourceResult
    {
        return SourceResult::failed(500, ['message' => 'The page has no table query to read records through.']);
    }

    /**
     * Sets what the list call asked for on the mounted page, after asking
     * the page whether this person may: a filter hidden from them, a column
     * they cannot see or a tab they are not shown is refused by name rather
     * than quietly ignored, since a list that ignored a filter would answer
     * as though it had applied it.
     */
    protected function narrow(ListRecords|RelationManager|ManageRelatedRecords $page, ToolCall $call): ?SourceResult
    {
        $table = $page->getTable();
        $errors = [];
        $search = $call->argument('search');
        $sort = $call->argument('sort');

        if (is_string($search) && $search !== '') {
            $table->isSearchable()
                ? $page->tableSearch = $search
                : $errors['search'] = ['This table cannot be searched.'];
        }

        // Only what the schema offered: a sort it left out, on a withheld
        // field say, is one Filament would happily apply.
        if (is_string($sort) && $sort !== '') {
            $column = ltrim($sort, '-');
            $sortable = $table->getSortableVisibleColumn($column);

            in_array($sort, $call->definition->input->get('sort')->enum ?? [], true) && $sortable !== null && ! $sortable->isToggledHidden()
                ? $page->tableSort = $column.':'.(str_starts_with($sort, '-') ? 'desc' : 'asc')
                : $errors['sort'] = ["This table cannot be ordered by [{$column}] for this user."];
        }

        $errors = [...$errors, ...$this->narrowRows($page, $call)];

        // As a sort is: only what the schema offered, and only what this
        // person's table shows, toggled on or not. Asked once the filters are
        // set, which a column's visibility may read.
        $asked = $call->argument('fields');
        $offered = $call->definition->input->get('fields.*')->enum ?? [];
        $columns = [...array_slice($offered, 0, 1), ...array_intersect($this->fields->columns($table), $offered)];
        $refused = array_filter(is_array($asked) ? $asked : [], fn (mixed $name): bool => ! in_array($name, $columns, true));

        if ($refused !== []) {
            $errors['fields'] = ['This table shows this user no ['.implode(', ', array_filter($refused, is_scalar(...))).'] column.'];
        }

        return $errors === [] ? null : self::refusedInputs($errors);
    }

    /** @param array<array-key, mixed> $errors */
    protected static function refusedInputs(array $errors): SourceResult
    {
        return SourceResult::failed(422, ['message' => 'The input was not valid.', 'errors' => $errors]);
    }

    /** Whether the call sets a tab or a filter of the table, and not a field of the action's form by that name. */
    protected function narrows(ToolCall $call): bool
    {
        foreach ($call->definition->input->fields as $path => $field) {
            if (array_intersect($field->origin, ['filament:filter', 'filament:tab']) !== [] && ! str_contains($path, '*') && Arr::has($call->arguments, $path)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Sets the tab and the filters a call asked for, which decide the rows
     * the table has, for a list of them and for an action on one alike.
     *
     * @return array<string, list<string>> what this person's table does not have, by input
     */
    protected function narrowRows(ListRecords|RelationManager|ManageRelatedRecords $page, ToolCall $call): array
    {
        $table = $page->getTable();
        $errors = [];
        $offered = $call->definition->input->get('tab');
        $tab = in_array('filament:tab', $offered->origin ?? [], true) ? $call->argument('tab') : null;

        if ((is_string($tab) && $tab !== '') || is_int($tab)) {
            $shown = $page->getCachedTabs()[$tab] ?? null;

            in_array((string) $tab, $offered->enum ?? [], true) && $shown instanceof Component && ! $shown->isHidden()
                ? $page->activeTab = (string) $tab
                : $errors['tab'] = ["This list has no [{$tab}] tab for this user."];
        }

        $filters = $page->tableFilters ?? [];

        foreach ($call->definition->input->fields as $path => $field) {
            // Present, null included: null clears a default, as a person can.
            if (! in_array('filament:filter', $field->origin, true) || str_contains($path, '*') || $field->wire === null || ! Arr::has($call->arguments, $path)) {
                continue;
            }

            $value = $call->argument($path);

            $name = explode('.', $field->wire->name, 2)[0];
            $within = explode('.', $field->wire->name, 2)[1] ?? null;

            if ($table->getFilter($name) === null) {
                $errors[$path] = ["This table has no [{$name}] filter for this user."];

                continue;
            }

            // Over what the filter mounted with, so a field the agent left
            // out keeps its default.
            $state = is_array($filters[$name] ?? null) ? $filters[$name] : [];
            $within === null ? $state = $value : Arr::set($state, $within, $value);
            $filters[$name] = $state;
        }

        $page->tableFilters = $filters;

        return $errors;
    }

    /**
     * The page class an action entry names: one of the resource's pages by
     * its key, or the index page for `table`, whose table holds the record
     * actions.
     *
     * @param  class-string<resource>  $resource
     * @return class-string<Page>|null
     */
    public static function pageClass(string $resource, string $page): ?string
    {
        $class = ($resource::getPages()[$page === 'table' ? 'index' : $page] ?? null)?->getPage();

        return is_string($class) && is_subclass_of($class, Page::class) ? $class : null;
    }

    /**
     * The record by its key, through the resource's own query, or null. A
     * key the model's binding refuses, such as a malformed UUID, is a record
     * that does not exist too, and so is one of a parent the call does not
     * name.
     *
     * @param  class-string<resource>  $resource
     * @param  (Closure(Builder<Model>): Builder<Model>)|null  $modifyQuery
     */
    public static function record(string $resource, mixed $key, ?Closure $modifyQuery = null): ?Model
    {
        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        try {
            $parent = self::parentRecord($resource);

            return $resource::resolveRecordRouteBinding($key, function (Builder $query) use ($resource, $parent, $modifyQuery): Builder {
                $query = $parent === null ? $query : $resource::scopeEloquentQueryToParent($query, $parent);

                return $modifyQuery === null ? $query : $modifyQuery($query);
            });
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    /**
     * The record a nested resource's are found under in this call, as each of
     * its pages finds it: through the parent's own resource, and under that
     * one's parent in turn. Null for a resource nested under none.
     *
     * @param  class-string<resource>  $resource
     */
    protected static function parentRecord(string $resource): ?Model
    {
        if ($resource::getParentResourceRegistration() === null) {
            return null;
        }

        $page = Arr::first(array_filter(array_map(fn (string $name): ?string => self::pageClass($resource, $name), array_keys($resource::getPages()))));
        $page = $page === null ? null : new $page;
        $page?->mountParentRecord();

        return $page?->getParentRecord() ?? throw new ModelNotFoundException;
    }

    /** The answer a record the resource does not show gets, the same as one that does not exist. */
    public static function notFound(): SourceResult
    {
        return SourceResult::failed(404, ['message' => 'No such record.'], null, ['code' => 'MCP_BRIDGE_NOT_FOUND']);
    }
}
