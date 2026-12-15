<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use Closure;
use Composer\InstalledVersions;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Enums\ActionStatus;
use Filament\Actions\Events\ActionCalled;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Notifications\NotificationMailbox;
use Filament\Pages\Concerns\InteractsWithHeaderActions;
use Filament\Resources\Events\RecordSaved;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\Page;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationGroup;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\RelationManagers\RelationManagerConfiguration;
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
        Table::class => ['getQuery', 'getColumns', 'getFilters', 'getFilter', 'isSearchable', 'getExtraSearchableColumns', 'getSortableVisibleColumn', 'getHeaderActions', 'getRecordActions'],
        Column::class => ['isSortable', 'isGloballySearchable', 'isToggledHidden', 'isToggledHiddenByDefault'],
        ListRecords::class => ['$tableFilters', '$tableSearch', '$tableSort', '$activeTab', 'getCachedTabs', 'getFilteredSortedTableQuery'],
        BaseFilter::class => ['getFormSchema'],
        SelectFilter::class => ['$options', 'queriesRelationships', 'getAttribute'],
        InteractsWithSchemas::class => ['updatedInteractsWithSchemas'],
        // The pages' own forms and the relation managers on a record's page.
        CreateRecord::class => ['create'],
        EditRecord::class => ['save'],
        RelationManager::class => ['$ownerRecord', '$pageClass', 'canViewForRecord', 'getRelationshipName'],
        RelationGroup::class => ['getManagers'],
        RecordSaved::class => [],
        // What `expose = all` reads to find the actions a panel offers.
        InteractsWithHeaderActions::class => ['getCachedHeaderActions'],
        ActionGroup::class => ['getFlatActions'],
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

        $previousRedirector = $this->container->make('redirect');

        try {
            // Nothing to find first: the page's own mount asks whether the
            // person may create, or see the list.
            if ($target->page === 'create') {
                return $this->onForm($page, null, $call);
            }

            if ($target->page === 'index') {
                return $this->onPage($target, $page, null, null, $call);
            }

            $key = $call->argument(FilamentExecutor::keyName($resource));

            // Through the resource's own query first, as `get` does, so a
            // record it does not show is not found, with the answer a missing
            // one gets, before any page or action is asked about it.
            $record = is_int($key) || is_string($key) ? $resource::resolveRecordRouteBinding($key) : null;

            if (! $record instanceof Model) {
                return self::notFound();
            }

            return match (true) {
                $target->relation !== null => $this->onRelation($target, $resource, $page, $key, $call),
                $target->page === 'edit' && $target->action === 'save' => $this->onForm($page, $key, $call),
                default => $this->onPage($target, $page, $record, $key, $call),
            };
        } finally {
            // Livewire swaps the redirector for the component it boots and
            // puts it back when it dehydrates one, which a page that is
            // never rendered never is.
            $this->container->instance('redirect', $previousRedirector);
        }
    }

    /** @param class-string<Page> $class */
    protected function onPage(FilamentActionTarget $target, string $class, ?Model $record, int|string|null $key, ToolCall $call): SourceResult
    {
        $table = $target->page === 'table';
        $page = $this->mount($class, $table || $key === null ? [] : ['record' => $key]);

        if ($page instanceof SourceResult) {
            return $page;
        }

        $context = [];

        if ($table && $record !== null) {
            $recordKey = $record->getKey();

            // The table finds the record through its own query, filters
            // included, and an action on a record the table does not show
            // is one the person could not have clicked.
            if (! $page instanceof HasTable || (! is_int($recordKey) && ! is_string($recordKey)) || $page->getTableRecord((string) $recordKey) === null) {
                return self::notFound();
            }

            $context = ['table' => true, 'recordKey' => (string) $recordKey];
        }

        return $this->runAction($page, $target->action, $context, $call, $record === null);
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
    protected function onRelation(FilamentActionTarget $target, string $resource, string $ownerClass, int|string $key, ToolCall $call): SourceResult
    {
        $manager = $target->relation === null ? null : self::relationManager($resource, $target->relation);

        if ($manager === null) {
            return SourceResult::failed(500, ['message' => "The resource no longer has the [{$target->relation}] relation manager this action was on."]);
        }

        $owner = $this->mount($ownerClass, ['record' => $key]);

        if ($owner instanceof SourceResult) {
            return $owner;
        }

        $ownerRecord = $owner instanceof EditRecord || $owner instanceof ViewRecord ? $owner->getRecord() : null;

        if (! $ownerRecord instanceof Model || ! $manager::canViewForRecord($ownerRecord, $ownerClass)) {
            return SourceResult::failed(403, ['message' => 'This user may not see these related records. Do not retry.']);
        }

        $livewire = $this->livewire->new($manager);

        if (! $livewire instanceof RelationManager) {
            return SourceResult::failed(500, ['message' => "[{$manager}] is not a relation manager."]);
        }

        // Locked properties the page passes it when it renders the manager.
        $livewire->ownerRecord = $ownerRecord;
        $livewire->pageClass = $ownerClass;
        trigger('mount', $livewire, [], null, null, []);

        $context = ['table' => true];
        $related = null;

        foreach ($call->definition->input->fields as $path => $field) {
            if (in_array('filament:related', $field->origin, true)) {
                $related = $call->argument($path);

                if ((! is_int($related) && ! is_string($related)) || $livewire->getTableRecord((string) $related) === null) {
                    return self::notFound();
                }

                $context['recordKey'] = (string) $related;
            }
        }

        return $this->runAction($livewire, $target->action, $context, $call, $related === null);
    }

    /**
     * Mounts the action on the component the way its modal opens, then runs
     * it with the agent's answers.
     *
     * @param  array<string, mixed>  $context
     * @param  bool  $recordless  whether the action makes a record rather than changing one
     */
    protected function runAction(Page|RelationManager $livewire, string $name, array $context, ToolCall $call, bool $recordless): SourceResult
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
        $data = $call->definition->input->get('data')?->origin === ['filament:data']
            ? $this->perRecordData($schema, $prefix, $call, $recordless)
            : $this->data($call, $recordless);

        return $data instanceof SourceResult ? $data : $this->call($livewire, $action, $schema, $prefix, $data);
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

        foreach ($schema?->getFlatFields(withHidden: true) ?? [] as $component) {
            $path = (string) $component->getStatePath();
            $top = explode('.', str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path, 2)[0];
            $fields[$top] = ($fields[$top] ?? true) && ! $component instanceof Hidden && ! $component instanceof BaseFileUpload;
        }

        $configured = $this->container->make('config')->get('mcp-bridge.security.fill_from_auth', []);
        $fromAuth = [];

        foreach (is_array($configured) ? $configured : [] as $name) {
            if (is_string($name)) {
                $fromAuth[] = $name;
            }
        }

        $errors = [];

        foreach (array_keys($sent) as $name) {
            if (in_array($name, $fromAuth, true)) {
                $errors["data.{$name}"] = ["[{$name}] is filled from the signed-in user, never sent."];
            } elseif (! ($fields[$name] ?? false)) {
                $errors["data.{$name}"] = ["This form has no [{$name}] field an agent can fill for this record."];
            }
        }

        if ($errors !== []) {
            return SourceResult::failed(422, ['message' => 'The input was not valid.', 'errors' => $errors]);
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
     * for this page and nothing else.
     *
     * @param  class-string<Page>  $class
     */
    protected function onForm(string $class, int|string|null $key, ToolCall $call): SourceResult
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

        try {
            $schema = $page->getSchema('form');

            if ($schema instanceof Schema) {
                $this->fill($page, $schema, 'data.', $this->data($call, $key === null));
            }

            $page instanceof CreateRecord ? $page->create() : $page->save();
        } catch (Halt|Cancel) {
            return $this->stopped($notifications);
        } catch (ValidationException $exception) {
            return $this->invalid($exception, 'data.');
        } finally {
            $this->forget($listener, RecordSaved::class);

            if ($mailbox !== null) {
                $this->container->instance(NotificationMailbox::class, $mailbox);
            }
        }

        if (! $saved) {
            return $this->stopped($notifications);
        }

        $redirect = $this->store->get($page, 'redirect');

        return SourceResult::ok(['data' => array_filter([
            'action' => $page instanceof CreateRecord ? 'create' : 'save',
            'status' => 'success',
            'record' => $page->getRecord()?->getKey(),
            'notifications' => $this->notifications($notifications),
            'redirect' => is_string($redirect) ? $redirect : null,
        ], fn (mixed $value): bool => $value !== null && $value !== [])]);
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
        $fields = [];
        $visible = $call->visibleArguments();

        foreach ($call->definition->input->fields as $field) {
            if (! in_array('filament:form', $field->origin, true)) {
                continue;
            }

            $top = explode('.', $field->path, 2)[0];
            $fields[$top] = true;

            // An action on a record leaves a field filled from the actor
            // alone: what allowed it was asked "may update", never "may
            // reassign". Only a record being made is filled with the actor.
            if (! $recordless && $field->filledFrom === 'auth') {
                unset($visible[$top]);
            }
        }

        return array_intersect_key($visible, $fields);
    }

    /** @param array<string, mixed> $data */
    protected function call(Page|RelationManager $page, Action $action, ?Schema $schema, string $prefix, array $data): SourceResult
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
                $this->fill($page, $schema, $prefix, $data);
            }

            $page->callMountedAction();
        } catch (Halt|Cancel) {
            return $this->stopped($notifications);
        } catch (ValidationException $exception) {
            return $this->invalid($exception, $prefix);
        } finally {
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

        // Reported, never followed: a redirect is where the panel would
        // have sent a person next.
        $redirect = $this->store->get($page, 'redirect');

        // A record the action made, such as a create's, is named so the
        // agent can read it next.
        return SourceResult::ok(['data' => array_filter([
            'action' => $action->getName(),
            'status' => 'success',
            'record' => $made instanceof Model && $made->wasRecentlyCreated ? $made->getKey() : null,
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
     * The form's answers, filled the way a person gives them: first through
     * the schema, so each component hydrates its own state the way it does
     * from a record (a Repeater turns a plain list into its keyed items),
     * then field by field in the form's order, each answer set and its
     * afterStateUpdated fired before the next. A live field that resets a
     * later one therefore resets it before the later answer is given, not
     * after.
     *
     * @param  array<string, mixed>  $data
     */
    protected function fill(Page|RelationManager $livewire, Schema $schema, string $prefix, array $data): void
    {
        if ($data === []) {
            return;
        }

        $state = $schema->getRawState();
        $current = [];

        foreach ($state instanceof Arrayable ? $state->toArray() : $state as $name => $value) {
            if (is_string($name)) {
                $current[$name] = $value;
            }
        }

        $schema->fill([...$current, ...$data]);

        $order = [];

        foreach ($schema->getFlatFields(withHidden: true) as $component) {
            $path = (string) $component->getStatePath();
            $order[] = explode('.', str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path, 2)[0];
        }

        foreach (array_unique([...array_intersect($order, array_keys($data)), ...array_keys($data)]) as $name) {
            // A list stays as fill() hydrated it; writing it again would undo that.
            if (! is_array($data[$name])) {
                // A handle on the same component: data_set() widens what it is given.
                $component = $livewire;
                data_set($component, $prefix.$name, $data[$name]);
            }

            $livewire->updatedInteractsWithSchemas($prefix.$name);
        }
    }

    /** Filament's validation, under the names the tool takes. */
    protected function invalid(ValidationException $exception, string $prefix): SourceResult
    {
        $errors = [];

        foreach ($exception->errors() as $path => $messages) {
            $errors[str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path] = $messages;
        }

        return SourceResult::failed(422, ['message' => 'The input was not valid.', 'errors' => $errors]);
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
        foreach (self::relationManagers($resource) as $class) {
            if ($class::getRelationshipName() === $relationship) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The resource's relation managers, each group opened.
     *
     * @param  class-string<resource>  $resource
     * @return list<class-string<RelationManager>>
     */
    public static function relationManagers(string $resource): array
    {
        $managers = [];

        foreach ($resource::getRelations() as $entry) {
            foreach ($entry instanceof RelationGroup ? $entry->getManagers() : [$entry] as $manager) {
                $class = $manager instanceof RelationManagerConfiguration ? $manager->relationManager : $manager;

                if (is_subclass_of($class, RelationManager::class)) {
                    $managers[] = $class;
                }
            }
        }

        return $managers;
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
