<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use Closure;
use Composer\InstalledVersions;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Enums\ActionStatus;
use Filament\Actions\Events\ActionCalled;
use Filament\Forms\Components\Select;
use Filament\Notifications\NotificationMailbox;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Cancel;
use Filament\Support\Exceptions\Halt;
use Filament\Tables\Columns\Column;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use KayedSpace\McpBridge\Data\FilamentActionTarget;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use Livewire\LivewireManager;
use Livewire\Mechanisms\DataStore;

use function Livewire\trigger;

use ReflectionMethod;
use Stringable;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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
        // What a list or a get answers from: the query the list page's table
        // runs, its page's override and every modifyQueryUsing() included,
        // and the state a list's search, sort, tab and filters are set on.
        Table::class => ['getQuery', 'getColumns', 'getFilters', 'getFilter', 'isSearchable', 'getExtraSearchableColumns', 'getSortableVisibleColumn'],
        Column::class => ['isSortable', 'isGloballySearchable', 'isToggledHidden', 'isToggledHiddenByDefault'],
        ListRecords::class => ['$tableFilters', '$tableSearch', '$tableSort', '$activeTab', 'getCachedTabs', 'getFilteredSortedTableQuery'],
        BaseFilter::class => ['getFormSchema'],
        SelectFilter::class => ['$options', 'queriesRelationships', 'getAttribute'],
        InteractsWithSchemas::class => ['updatedInteractsWithSchemas'],
        Action::class => ['mount', 'isDisabled', 'isAuthorized', 'getStatus', 'callBeforeFormFilled', 'callAfterFormFilled', 'isWizard', 'getLabel', 'getModalDescription', '$url', '$extraModalFooterActions', '$schema', '$isConfirmationRequired', '$color', '$defaultColor'],
        Component::class => ['getStatePath', 'getContainer', '$isHidden', '$isVisible'],
        Select::class => ['$isMultiple', '$relationship', '$options'],
        Schema::class => ['fill', 'getRawState', 'getComponents', 'getValidationRules', 'getFlatFields'],
        ActionCalled::class => [],
        ActionStatus::class => [],
        // Caught by name: a class that no longer exists never matches, and a
        // halt would then answer as a server error after its writes.
        Halt::class => [],
        Cancel::class => [],
    ];

    /** The Livewire functions a run calls, beside the members above. */
    public const FUNCTIONS = ['Livewire\trigger'];

    public function __construct(
        protected LivewireManager $livewire,
        protected DataStore $store,
        protected Container $container,
        protected Dispatcher $events,
    ) {}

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
    public function run(FilamentActionTarget $target, string $resource, ToolCall $call): SourceResult
    {
        $missing = $this->missing();

        if ($missing !== null) {
            return SourceResult::failed(500, [
                'message' => "This Filament action cannot run here: {$this->versions()} lacks [{$missing}], which running an action relies on.",
            ], null, ['code' => 'MCP_BRIDGE_SERVER_ERROR']);
        }

        $page = self::pageClass($resource, $target->page);

        if ($page === null) {
            return SourceResult::failed(500, ['message' => "The resource no longer has the [{$target->page}] page this action was on."]);
        }

        $key = $call->argument(FilamentExecutor::keyName($resource));

        // Through the resource's own query first, as `get` does, so a record
        // it does not show is not found, with the answer a missing one gets,
        // before any page or action is asked about it.
        $record = is_int($key) || is_string($key) ? $resource::resolveRecordRouteBinding($key) : null;

        if (! $record instanceof Model) {
            return self::notFound();
        }

        $previousRedirector = $this->container->make('redirect');

        try {
            return $this->onPage($target, $page, $record, $key, $call);
        } finally {
            // Livewire swaps the redirector for the component it boots and
            // puts it back when it dehydrates one, which a page that is
            // never rendered never is.
            $this->container->instance('redirect', $previousRedirector);
        }
    }

    /** @param class-string<Page> $class */
    protected function onPage(FilamentActionTarget $target, string $class, Model $record, int|string $key, ToolCall $call): SourceResult
    {
        $table = $target->page === 'table';
        $page = $this->mount($class, $table ? [] : ['record' => $key]);

        if ($page instanceof SourceResult) {
            return $page;
        }

        $context = [];

        if ($table) {
            $recordKey = $record->getKey();

            // The table finds the record through its own query, filters
            // included, and an action on a record the table does not show
            // is one the person could not have clicked.
            if (! $page instanceof HasTable || (! is_int($recordKey) && ! is_string($recordKey)) || $page->getTableRecord((string) $recordKey) === null) {
                return self::notFound();
            }

            $context = ['table' => true, 'recordKey' => (string) $recordKey];
        }

        $page->mountedActions[] = ['name' => $target->action, 'arguments' => [], 'context' => $context];
        $index = array_key_last($page->mountedActions);
        $action = $page->getMountedAction();

        // Asked here, whatever the release does on its own: some releases
        // resolve an action the person is not authorised for and leave the
        // refusal to the modal that never opens.
        if (! $action instanceof Action || $action->isDisabled() || ! $action->isAuthorized()) {
            return SourceResult::failed(403, ['message' => 'This action is not available to this user for this record. Do not retry.']);
        }

        $schema = (new ReflectionMethod($page, 'getMountedActionSchema'))->invokeArgs($page, ['mountedAction' => $action]);
        $schema = $schema instanceof Schema ? $schema : null;

        return $this->call($page, $action, $schema, "mountedActions.{$index}.data.", $this->data($call));
    }

    /**
     * The form arguments, keyed by field. Everything else the agent sent is
     * the record key or the package's own inputs, neither of which is the
     * form's.
     *
     * @return array<string, mixed>
     */
    protected function data(ToolCall $call): array
    {
        $fields = [];

        foreach ($call->definition->input->fields as $field) {
            if (in_array('filament:form', $field->origin, true)) {
                $fields[explode('.', $field->path, 2)[0]] = true;
            }
        }

        return array_intersect_key($call->visibleArguments(), $fields);
    }

    /** @param array<string, mixed> $data */
    protected function call(Page $page, Action $action, ?Schema $schema, string $prefix, array $data): SourceResult
    {
        $called = false;

        // The one signal that the action ran to its end: dispatched after
        // its `after` hook, and never reached by a halt or a cancel. What
        // callMountedAction() returns is null for those and for success
        // alike.
        $listener = function (mixed $fired) use (&$called, $action): void {
            if ($fired === $action) {
                $called = true;
            }
        };

        // Where a release keeps no mailbox, notifications stay where it puts them.
        $mailbox = class_exists(NotificationMailbox::class) ? $this->container->make(NotificationMailbox::class) : null;
        $notifications = $mailbox === null ? null : $this->captureNotifications();
        $this->events->listen(ActionCalled::class, $listener);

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

            if ($schema !== null && $data !== []) {
                $state = $schema->getRawState();
                $defaults = [];

                foreach ($state instanceof Arrayable ? $state->toArray() : $state as $name => $value) {
                    if (is_string($name)) {
                        $defaults[$name] = $value;
                    }
                }

                // Filled through the schema rather than written to the
                // property, so each component hydrates its own state the way
                // it does from a record: a Repeater turns a plain list into
                // its keyed items, and the rules point at them.
                $schema->fill([...$defaults, ...$data]);

                // fill() runs hydration hooks only. afterStateUpdated is what
                // a person typing into the field would have fired.
                foreach (array_keys($data) as $name) {
                    $page->updatedInteractsWithSchemas($prefix.$name);
                }
            }

            $page->callMountedAction();
        } catch (Halt|Cancel) {
            return $this->stopped($notifications);
        } catch (ValidationException $exception) {
            $errors = [];

            foreach ($exception->errors() as $path => $messages) {
                $errors[str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path] = $messages;
            }

            return SourceResult::failed(422, ['message' => 'The input was not valid.', 'errors' => $errors]);
        } finally {
            $this->forget($listener);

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

        // Reported, never followed: a redirect is where the panel would
        // have sent a person next.
        $redirect = $this->store->get($page, 'redirect');

        return SourceResult::ok(['data' => array_filter([
            'action' => $action->getName(),
            'status' => 'success',
            'notifications' => $this->notifications($notifications),
            'redirect' => is_string($redirect) ? $redirect : null,
        ], fn (mixed $value): bool => $value !== null && $value !== [])]);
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
    protected function forget(Closure $listener): void
    {
        if (! method_exists($this->events, 'getRawListeners')) {
            return;
        }

        $registered = $this->events->getRawListeners()[ActionCalled::class] ?? [];

        $this->events->forget(ActionCalled::class);

        foreach (is_array($registered) ? $registered : [] as $kept) {
            if ($kept !== $listener && (is_string($kept) || is_array($kept) || $kept instanceof Closure)) {
                $this->events->listen(ActionCalled::class, $kept);
            }
        }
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

        return $page;
    }

    /**
     * The query the resource's list page runs for its table, mounted for the
     * actor: the page's own getTableQuery(), which it may override, with
     * every modifyQueryUsing() scope and the default tab applied. That is
     * what decides which records the panel shows this person, and the
     * resource's getEloquentQuery() alone is only where it starts.
     *
     * With a list call, the table's search, sort, tab and filters are set
     * from its arguments, over the defaults the page mounted with, and the
     * query is the one the table shows: Filament's own filtered and sorted
     * query, so a filter or a sort means what it means on the page.
     *
     * @param  class-string<resource>  $resource
     * @return Builder<Model>|SourceResult
     */
    public function tableQuery(string $resource, ?ToolCall $call = null): Builder|SourceResult
    {
        $class = self::pageClass($resource, 'table');

        if ($class === null) {
            return SourceResult::failed(500, ['message' => 'The resource no longer has the list page whose table decides which records it shows.']);
        }

        $previousRedirector = $this->container->make('redirect');

        try {
            $page = $this->mount($class, []);

            if ($page instanceof SourceResult) {
                return $page;
            }

            if (! $page instanceof HasTable) {
                return SourceResult::failed(500, ['message' => 'The resource\'s list page has no table query to read records through.']);
            }

            if ($call === null) {
                $query = $page->getTable()->getQuery();
            } elseif (! $page instanceof ListRecords) {
                return SourceResult::failed(500, ['message' => 'The resource\'s index page is not a list page whose table a list can be narrowed through.']);
            } else {
                $refused = $this->narrow($page, $call);

                if ($refused !== null) {
                    return $refused;
                }

                $query = $page->getFilteredSortedTableQuery();
            }

            return $query instanceof Builder
                ? $query
                : SourceResult::failed(500, ['message' => 'The resource\'s list page has no table query to read records through.']);
        } finally {
            $this->container->instance('redirect', $previousRedirector);
        }
    }

    /**
     * Sets what the list call asked for on the mounted page, after asking
     * the page whether this person may: a filter hidden from them, a column
     * they cannot see or a tab they are not shown is refused by name rather
     * than quietly ignored, since a list that ignored a filter would answer
     * as though it had applied it.
     */
    protected function narrow(ListRecords $page, ToolCall $call): ?SourceResult
    {
        $table = $page->getTable();
        $errors = [];
        $search = $call->argument('search');
        $sort = $call->argument('sort');
        $tab = $call->argument('tab');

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

        if ((is_string($tab) && $tab !== '') || is_int($tab)) {
            $shown = $page->getCachedTabs()[$tab] ?? null;

            in_array((string) $tab, $call->definition->input->get('tab')->enum ?? [], true) && $shown instanceof Component && ! $shown->isHidden()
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

        if ($errors !== []) {
            return SourceResult::failed(422, ['message' => 'The input was not valid.', 'errors' => $errors]);
        }

        $page->tableFilters = $filters;

        return null;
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

    /** The answer a record the resource does not show gets, the same as one that does not exist. */
    public static function notFound(): SourceResult
    {
        return SourceResult::failed(404, ['message' => 'No such record.'], null, ['code' => 'MCP_BRIDGE_NOT_FOUND']);
    }
}
