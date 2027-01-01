<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Models\Contracts\FilamentUser;
use Filament\Models\Contracts\HasTenants;
use Filament\Panel;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Pages\ViewRecord;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Filament\Tables\Table;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use JsonSerializable;
use KayedSpace\McpBridge\Audit\Redactor;
use KayedSpace\McpBridge\Contracts\ExecutesTools;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\FilamentActionTarget;
use KayedSpace\McpBridge\Data\FilamentRelationTarget;
use KayedSpace\McpBridge\Data\FilamentTarget;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Discovery\FilamentFieldReader;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\McpBridgeManager;
use KayedSpace\McpBridge\Uploads\Uploads;
use Throwable;
use WeakMap;

/**
 * Reads a Filament resource, or runs one of its actions, the way its panel
 * would for the same person.
 *
 * Filament asks its questions of the panel's own guard, not the default one,
 * and inside an MCP request the default is this package's token guard, so
 * every check would see nobody and deny. The actor is set on both, and the
 * panel's guard is made the default, for the length of the call; the panel
 * is made current so the resource's own code reads the panel it expects;
 * and all of it is put back afterwards.
 */
class FilamentExecutor implements ExecutesTools
{
    /**
     * The Gate abilities a tool's authority names under
     * `sources.filament.authority = resource`, each with the resource class
     * after the comma: may the caller open the resource, and may they also
     * create one, as the panel asks before it shows either.
     */
    public const ACCESS = 'mcp-bridge.canAccess';

    public const CREATE = 'mcp-bridge.canCreate';

    /**
     * The Gate ability every Filament tool is listed behind, with its
     * resource and its panel: may the caller enter the panel at all. A call
     * meets the same door inside entered(), so this only keeps the list
     * from offering what every call would refuse.
     */
    public const ENTER = 'mcp-bridge.enterPanel';

    /**
     * What each panel answered each person while tools are listed: the
     * tenant they are let into, null for a panel with none, false for
     * someone kept out. So a list of a hundred tools asks canAccessPanel()
     * and looks the tenant up once per panel. Keyed by the person's own
     * object, so nothing outlives the request that asked, and never read by
     * a call. Static, because the Gate builds an executor for each question
     * it asks.
     *
     * @var WeakMap<Authenticatable, array<string, Model|false|null>>|null
     */
    protected static ?WeakMap $doors = null;

    public function __construct(
        protected Application $app,
        protected AuthFactory $auth,
        protected McpBridgeManager $bridge,
        protected Repository $config,
        protected FilamentActionRunner $actions,
        protected ExceptionHandler $exceptions,
        protected FilamentFieldReader $fields,
        protected Redactor $redactor,
    ) {}

    /**
     * `sources.filament.panel` as written: each panel id, with the settings
     * its entry carries when it is written `'id' => [...]`, as an entry of
     * `resources` is. None for null, which means Filament's default panel,
     * and for an empty list, which means no panel at all.
     *
     * @return array<string, array<array-key, mixed>>
     */
    public function panelEntries(): array
    {
        $named = $this->config->get('mcp-bridge.sources.filament.panel');
        $entries = [];

        foreach (is_array($named) ? $named : [$named] as $key => $value) {
            [$id, $settings] = is_int($key) ? [$value, []] : [$key, $value];

            if (is_string($id) && $id !== '') {
                $entries[$id] ??= is_array($settings) ? $settings : [];
            }
        }

        return $entries;
    }

    /** @return list<string> the panel ids `sources.filament.panel` names, in its order */
    public function panelIds(): array
    {
        return array_map(strval(...), array_keys($this->panelEntries()));
    }

    /**
     * One setting as a panel has it: its own entry's, else the source's, so
     * a panel that says nothing is served as the source says. Dotted, as
     * `scopes.read` is.
     */
    public function setting(?Panel $panel, string $key): mixed
    {
        $own = $panel === null ? [] : ($this->panelEntries()[$panel->getId()] ?? []);

        return Arr::has($own, $key) ? Arr::get($own, $key) : $this->config->get("mcp-bridge.sources.filament.{$key}");
    }

    /**
     * The panels resources are found on, in the order configuration names
     * them. Only a panel somebody named, or Filament's default when nothing
     * is named: a panel is never served for merely being registered. An id
     * nobody registered is left out, and the doctor names it.
     *
     * @return list<Panel>
     */
    public function panels(): array
    {
        $ids = $this->panelIds();

        try {
            if ($ids === [] && ! is_array($this->config->get('mcp-bridge.sources.filament.panel'))) {
                return [Filament::getDefaultPanel()];
            }

            return array_values(array_filter(array_map(fn (string $id): ?Panel => Filament::getPanels()[$id] ?? null, $ids)));
        } catch (Throwable) {
            // No panel is the default; the source's refusal says so.
            return [];
        }
    }

    /**
     * Every panel a resource is served through, by id and in order: the
     * panel or panels its entry names, else each panel of
     * `sources.filament.panel` that registers it, else the first of them,
     * whose refusal says the resource is not there. Null for a panel an
     * entry names and nobody registered.
     *
     * @return array<string, Panel|null>
     */
    public function panelsFor(string $resource): array
    {
        $entry = $this->config->array('mcp-bridge.sources.filament.resources', [])[$resource] ?? null;
        $own = is_array($entry) ? ($entry['panel'] ?? null) : null;
        $panels = [];

        foreach (is_array($own) ? $own : [$own] as $id) {
            if (is_string($id) && $id !== '') {
                try {
                    $panels[$id] = Filament::getPanels()[$id] ?? null;
                } catch (Throwable) {
                    $panels[$id] = null;
                }
            }
        }

        if ($panels !== []) {
            return $panels;
        }

        $named = $this->panels();

        foreach ($named as $panel) {
            if (in_array($resource, $panel->getResources(), true)) {
                $panels[$panel->getId()] = $panel;
            }
        }

        return $panels === [] && isset($named[0]) ? [$named[0]->getId() => $named[0]] : $panels;
    }

    /** The first panel a resource is served through, or the first panel named when no resource is given. */
    public function panelFor(?string $resource = null): ?Panel
    {
        return $resource === null
            ? ($this->panels()[0] ?? null)
            : (array_values($this->panelsFor($resource))[0] ?? null);
    }

    /**
     * The Gate ability behind ACCESS: whether the resource lets the caller
     * in, asked of the resource itself inside its panel, as the panel asks
     * before it shows the resource in its navigation or opens any page of it.
     */
    public function allowsAccess(Authenticatable $user, string $resource, ?string $panel = null, bool $listing = false): bool
    {
        return $this->asks($user, $resource, fn (string $resource): bool => $resource::canAccess(), $panel, $listing);
    }

    /**
     * The Gate ability behind ENTER. Nobody, a panel nobody registered and
     * a class that is not a resource are all kept out.
     */
    public function allowsEntry(Authenticatable $user, string $resource, string $panel): bool
    {
        try {
            $entered = Filament::getPanels()[$panel] ?? null;

            return $entered !== null
                && is_subclass_of($resource, Resource::class)
                && $this->mayEnter($user, $entered, $this->auth->guard($entered->getAuthGuard()), $resource, listing: true);
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return false;
        }
    }

    /** The Gate ability behind CREATE: ACCESS, and the resource's own canCreate(). */
    public function allowsCreate(Authenticatable $user, string $resource, ?string $panel = null, bool $listing = false): bool
    {
        return $this->asks($user, $resource, fn (string $resource): bool => $resource::canAccess() && $resource::canCreate(), $panel, $listing);
    }

    /**
     * A resource that cannot answer hides the tool rather than failing the
     * whole list it was asked for, and is reported, because a silent no would
     * look like a permission nobody gave.
     *
     * Asked inside the panel the tool is served through, which the gate
     * names. A panel the resource is no longer served through answers no,
     * never another panel in its place: a manifest compiled before the
     * configuration changed must not be answered by a different door.
     *
     * @param  Closure(class-string<resource>): bool  $question
     */
    protected function asks(Authenticatable $user, string $resource, Closure $question, ?string $through, bool $listing): bool
    {
        $panel = $through === null ? $this->panelFor($resource) : ($this->panelsFor($resource)[$through] ?? null);

        if ($panel === null || ! is_subclass_of($resource, Resource::class)) {
            return false;
        }

        try {
            return $this->entered($user, $panel, $resource, fn (): bool => $question($resource), $listing) === true;
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            return false;
        }
    }

    /**
     * What a record is found by: the resource's own route key, as its pages
     * resolve one, so the agent asks for a record the way a URL does.
     *
     * @param  class-string<resource>  $resource
     */
    public static function keyName(string $resource): string
    {
        $model = $resource::getModel();

        return $resource::getRecordRouteKeyName() ?? (new $model)->getRouteKeyName();
    }

    public function execute(ToolCall $call): SourceResult
    {
        return $this->within($call, fn (FilamentTarget|FilamentActionTarget|FilamentRelationTarget $target, string $resource): SourceResult => match (true) {
            $target instanceof FilamentActionTarget => $this->actions->run($target, $resource, $call),
            $target instanceof FilamentRelationTarget => $this->relatedList($target, $resource, $call),
            $target->operation === 'get' => $this->get($resource, $call),
            default => $this->list($resource, $call),
        });
    }

    /**
     * What a confirmation names: the record's title and the configured
     * preview fields, read as the actor through the checks the call itself
     * will meet, so a record the actor could not act on is answered as not
     * found here rather than named.
     */
    public function preview(ToolCall $call): SourceResult
    {
        return $this->within($call, function (FilamentTarget|FilamentActionTarget|FilamentRelationTarget $target, string $resource) use ($call): SourceResult {
            // A list of related records names no record but the owner, which
            // is only asked for by key: what it answers is what it reads.
            if ($target instanceof FilamentRelationTarget) {
                return SourceResult::ok(['subject' => []]);
            }

            $subject = $this->subject($target, $resource, $call);

            // The modal's words are the application's own sentences, which
            // withhold and redact cannot reach, so they are stated only when
            // the application says they may be. The zone each time is read
            // in, for this person and record, is stated whenever there is one.
            $words = $this->config->boolean('mcp-bridge.sources.filament.modal_in_confirmation', false);
            $clock = array_filter($call->definition->input->fields, fn (Field $field): bool => in_array('filament:zone', $field->origin, true)) !== [];
            // An answer only the form can refuse: one to a field kept from
            // agents, or a group or a list, whatever was sent for it, where
            // the form can have a field the tool was compiled without. Refused
            // here, nobody is asked to agree to it and no secret among them is
            // written down.
            $refusable = array_filter(
                $call->definition->input->fields,
                fn (Field $field): bool => array_intersect(['filament:form', 'filament:data'], $field->origin) !== []
                    && array_key_exists($top = explode('.', $field->path, 2)[0], $call->arguments)
                    && ($field->hidden || in_array($field->type, [FieldType::Array, FieldType::Object], true) || is_array($call->arguments[$top])),
            ) !== [];

            if (! $target instanceof FilamentActionTarget || ! $subject->successful() || (! $words && ! $clock && ! $refusable)) {
                return $subject;
            }

            // The action mounted as its modal opens, for what the modal says.
            // Mounted for the zones or the answers alone, a form that fails to
            // open leaves the confirmation as it was; the call meets the
            // failure itself.
            try {
                $modal = $this->actions->run($target, $resource, $call, preview: true);
            } catch (Throwable $exception) {
                return $words ? throw $exception : $subject;
            }

            if (! $modal->successful() || ! is_array($subject->payload) || ! is_array($modal->payload)) {
                return $words || $modal->status === 422 || isset($modal->meta['audit_mask']) ? $modal : $subject;
            }

            return SourceResult::ok(
                [...$subject->payload, ...($words ? $modal->payload : array_intersect_key($modal->payload, ['time_zones' => true]))],
                meta: array_intersect_key($modal->meta, ['audit_mask' => true]),
            );
        });
    }

    /**
     * @param  Closure(FilamentTarget|FilamentActionTarget|FilamentRelationTarget, class-string<resource>): SourceResult  $work
     */
    protected function within(ToolCall $call, Closure $work): SourceResult
    {
        $target = $call->definition->target;

        if (! $target instanceof FilamentTarget && ! $target instanceof FilamentActionTarget && ! $target instanceof FilamentRelationTarget) {
            return SourceResult::failed(500, ['message' => 'This tool is not backed by a Filament resource.']);
        }

        // A local, so the check holds inside the closure below as well.
        $resource = $target->resource;

        if (! is_subclass_of($resource, Resource::class)) {
            return SourceResult::failed(500, ['message' => 'This tool is not backed by a Filament resource.']);
        }

        $panel = Filament::getPanels()[$target->panel] ?? null;

        if ($panel === null) {
            return SourceResult::failed(500, ['message' => "The [{$target->panel}] panel is no longer registered."]);
        }

        try {
            return $this->entered($call->actor, $panel, $resource, function () use ($call, $target, $resource, $work, $panel): SourceResult {
                // What every page of the resource asks on mount, before its
                // own check, of each resource it is nested under as well. It
                // is canViewAny() unless the resource says otherwise. Asked
                // before any parent is looked for, so nobody it keeps out
                // learns which of them exist.
                foreach ([...array_column(FilamentActionRunner::parents($resource), 'resource'), $resource] as $asked) {
                    if (! $asked::canAccess()) {
                        throw new AuthorizationException;
                    }
                }

                // Asked on the call too, so switching files off holds before
                // the manifest is built again.
                $files = $this->setting($panel, 'files') === true ? [] : Uploads::in($call);

                if ($files !== []) {
                    return SourceResult::failed(422, [
                        'message' => 'The input was not valid.',
                        'errors' => array_map(fn (): array => ['This form takes no file from an agent any more; leave it out.'], $files),
                    ]);
                }

                return $this->actions->underParents($resource, $call, fn (): SourceResult => $work($target, $resource));
            }) ?? SourceResult::failed(403, ['message' => 'This user may not use this panel. Do not retry.']);
        } catch (AuthorizationException $exception) {
            return SourceResult::failed(403, [
                'message' => $exception->getMessage() === ''
                    ? 'Not allowed for this user. Do not retry.'
                    : $exception->getMessage(),
            ], $exception);
        } catch (Throwable $exception) {
            return SourceResult::failed(500, null, $exception);
        }
    }

    /**
     * Runs the work as the actor inside the panel, the way a request to it
     * would: the panel current, the actor on its guard, and that guard the
     * default. Null when the actor may not enter the panel at all.
     * Everything is put back afterwards, whatever the work does.
     *
     * @template TReturn
     *
     * @param  class-string<resource>  $resource
     * @param  Closure(): TReturn  $work
     * @param  bool  $listing  whether the panel's door and the tenant may be what this list already found
     * @return TReturn|null
     */
    protected function entered(Authenticatable $actor, Panel $panel, string $resource, Closure $work, bool $listing = false): mixed
    {
        $guard = $this->auth->guard($panel->getAuthGuard());
        $previousPanel = Filament::getCurrentPanel();
        $previousTenant = Filament::getTenant();
        $previousUser = $guard->hasUser() ? $guard->user() : null;

        try {
            if (! $this->mayEnter($actor, $panel, $guard, $resource, $listing)) {
                return null;
            }

            $tenant = $listing && $actor instanceof FilamentUser ? $this->door($actor, $panel) : $this->tenant($actor, $panel);

            if ($tenant === false) {
                return null;
            }

            Filament::setCurrentPanel($panel);
            $guard->setUser($actor);

            if ($tenant !== null) {
                // Filament registers the scope that keeps a tenant's records
                // apart, and the observer that gives a new record its
                // tenant, when a request boots the panel. A tool call boots
                // none, and without them setting the tenant scopes nothing.
                $panel->bootTenancy();
                Filament::setTenant($tenant);
            }

            return $this->bridge->actingAs($actor, function () use ($panel, $work): mixed {
                // The panel guard as the default too, for the call: an
                // action's authorize() and the closures that decide what it
                // shows ask Gate and auth(), which read the default guard,
                // while resource policies read the panel's. With the actor on
                // one and not the other the two would disagree.
                $previousDefault = $this->config->get('auth.defaults.guard');
                $this->auth->shouldUse($panel->getAuthGuard());

                try {
                    if (! $panel->hasDatabaseTransactions()) {
                        return $work();
                    }

                    // Filament gives each action the panel's transaction when a
                    // request boots the panel, and a tool call boots none.
                    /** @var TReturn */
                    return Action::configureUsing(fn (Action $action): Action => $action->databaseTransaction(), during: $work);
                } finally {
                    $this->auth->shouldUse(is_string($previousDefault) ? $previousDefault : null);
                }
            });
        } finally {
            // After the bridge put the default guard back, because the panel
            // guard may be that same guard, and what it held before this
            // call is what it must hold after.
            $this->restore($guard, $previousUser);
            Filament::setTenant($previousTenant, isQuiet: true);
            Filament::setCurrentPanel($previousPanel);
        }
    }

    /**
     * Whether the panel's own entry switches its tenancy on. Never read
     * from the source's settings, which would switch on every panel at
     * once, and nothing but `true` does, so a typo serves no tenant.
     */
    public function servesTenancy(Panel $panel): bool
    {
        return ($this->panelEntries()[$panel->getId()]['tenancy'] ?? null) === true;
    }

    /** Whether the application says which tenant a request belongs to. */
    public function resolvesTenant(): bool
    {
        return $this->app->bound(ResolvesTenant::class);
    }

    /**
     * The tenant a call into the panel runs in: null for a panel with no
     * tenancy, and false when the panel has one and the call has no tenant
     * it may run in, which keeps the caller out. Filament's scope filters
     * nothing while no tenant is set, so every way of not knowing refuses.
     *
     * The tenant is never the agent's to name. It is the one the
     * application's `ResolvesTenant` says the request belongs to, and only
     * for a panel whose entry says `tenancy`, because that the resolver's
     * key is the key of this panel's tenant is the application's to assert.
     * Found by that key, never by the slug a URL would carry, and only for
     * someone the tenant lets in, as the panel's own middleware asks. That
     * last check is the one every credential meets: the token guard has
     * matched a package token to its binding, and an OAuth or Sanctum
     * token is bound to nothing.
     */
    public function tenant(Authenticatable $actor, Panel $panel): Model|false|null
    {
        if (! $panel->hasTenancy()) {
            return null;
        }

        if (! $this->servesTenancy($panel) || ! $this->resolvesTenant() || ! $actor instanceof HasTenants) {
            return false;
        }

        $key = $this->app->make(ResolvesTenant::class)->current();
        $model = $panel->getTenantModel();

        if ($key === null || $key === '' || $model === null) {
            return false;
        }

        $instance = new $model;

        // A key that could not be this model's names no tenant, and is
        // never sent to the database: PostgreSQL answers text for an
        // integer key with an error, which also ends the transaction the
        // call is in, where another database finds nothing.
        $couldBeKey = match (true) {
            in_array(HasUuids::class, class_uses_recursive($instance), true) => Str::isUuid($key),
            $instance->getKeyType() === 'int' => is_int($key) || ctype_digit($key),
            default => true,
        };

        if (! $couldBeKey) {
            return false;
        }

        $tenant = $instance->newQuery()->find($key);

        return $tenant instanceof Model && $actor->canAccessTenant($tenant) ? $tenant : false;
    }

    /**
     * Filament's own Authenticate middleware, which a tool call never passes
     * through: a FilamentUser must be let into the panel, and any other user
     * only in a local environment. The actor must also be a user the panel's
     * guard could have signed in, or the panel's policies are asked about
     * someone from another table who happens to share an id.
     *
     * A panel that requires a verified email keeps out a user who has not
     * verified one, as its EnsureEmailIsVerified middleware would. Its
     * multi-factor challenge is not asked: that guards signing in to the
     * browser, and the token is a credential of its own.
     *
     * @param  class-string<resource>  $resource
     */
    protected function mayEnter(Authenticatable $actor, Panel $panel, Guard $guard, string $resource, bool $listing = false): bool
    {
        $provider = method_exists($guard, 'getProvider') ? $guard->getProvider() : null;

        if ($provider instanceof EloquentUserProvider && ! $actor instanceof ($provider->getModel())) {
            return false;
        }

        if ($resource::isEmailVerificationRequired($panel) && $actor instanceof MustVerifyEmail && ! $actor->hasVerifiedEmail()) {
            return false;
        }

        if (! $actor instanceof FilamentUser) {
            return $this->app->environment('local');
        }

        // With the tenant too, which a list asks of every tool as a call
        // does of its own.
        return $listing ? $this->door($actor, $panel) !== false : $actor->canAccessPanel($panel);
    }

    /**
     * What the panel answers this person, asked once while their tools are
     * listed. Remembered under the tenant the request belongs to, so an
     * answer never outlives it.
     */
    protected function door(Authenticatable&FilamentUser $actor, Panel $panel): Model|false|null
    {
        self::$doors ??= new WeakMap;
        $doors = self::$doors[$actor] ?? [];
        $door = $panel->getId().($panel->hasTenancy() && $this->resolvesTenant() ? '@'.$this->app->make(ResolvesTenant::class)->current() : '');

        if (! array_key_exists($door, $doors)) {
            $doors[$door] = $actor->canAccessPanel($panel) ? $this->tenant($actor, $panel) : false;
            self::$doors[$actor] = $doors;
        }

        return $doors[$door];
    }

    /** @param class-string<resource> $resource */
    protected function list(string $resource, ToolCall $call): SourceResult
    {
        $resource::authorizeViewAny();

        $list = $this->actions->tableList($resource, $call);

        if ($list instanceof SourceResult) {
            return $list;
        }

        return $this->rows($list['query'], $list['table'], self::keyName($resource), $call);
    }

    /**
     * One record's related records, a page at a time, as the relation
     * manager on its page or the page that manages them shows them.
     *
     * @param  class-string<resource>  $resource
     */
    protected function relatedList(FilamentRelationTarget $target, string $resource, ToolCall $call): SourceResult
    {
        $list = $this->actions->relatedList($target, $resource, $call);

        return $list instanceof SourceResult
            ? $list
            : $this->rows($list['query'], $list['table'], $list['query']->getModel()->getKeyName(), $call, $list['livewire']);
    }

    /**
     * A page of a table's records: the columns asked for, those this person
     * is shown on each record, and the key an agent finds one by.
     *
     * @param  Builder<Model>  $query
     * @param  string  $found  the field each row carries whether or not the table shows it
     * @param  RelationManager|ManageRelatedRecords|null  $related  the component whose relationship the table shows
     */
    protected function rows(Builder $query, Table $table, string $found, ToolCall $call, RelationManager|ManageRelatedRecords|null $related = null): SourceResult
    {
        // The columns asked for, each already one this person's table shows,
        // or the ones it shows before anyone toggles one.
        $asked = $call->argument('fields');
        $columns = is_array($asked) && $asked !== []
            ? array_values(array_filter($asked, is_string(...)))
            : $this->fields->untoggledColumns($table);
        $fields = array_values(array_filter($this->fields($call), fn (string $field): bool => $field === $found || in_array($field, $columns, true)));

        $query->with($this->relations($query->getModel(), $fields));

        // A page needs an order to be a page: without the key last, a
        // database may hand a row that ties on the sort to two pages and
        // another to none.
        $key = $query->getModel()->getKeyName();
        $ordered = array_filter(
            $query->getQuery()->orders ?? [],
            fn (mixed $order): bool => is_array($order) && in_array($order['column'] ?? null, [$key, $query->getModel()->getQualifiedKeyName()], true),
        );

        if ($ordered === []) {
            $query->orderBy($query->getModel()->getQualifiedKeyName());
        }

        // A record attached twice is two rows with one key, told apart by
        // the key of the link.
        $linked = $related !== null && $table->hasPivotRecordKeys();

        if ($linked) {
            $query->orderBy('filament_pivot_key');
        }

        // Bounded by what the compiled schema offered, as a model list is:
        // the agent's context is the real limit, and the schema already
        // holds the number.
        $perPage = $call->definition->input->get('per_page');
        $max = is_int($perPage?->max) ? $perPage->max : 15;
        $default = is_int($perPage?->default) ? $perPage->default : min(15, $max);
        $requested = $call->argument('per_page');
        $page = $call->argument('page');

        $paginator = $query->paginate(
            perPage: is_numeric($requested) && (int) $requested >= 1 ? min((int) $requested, $max) : $default,
            page: is_numeric($page) ? max((int) $page, 1) : 1,
        );

        if ($related !== null) {
            $this->actions->withPivots($related, $paginator);
        }

        return SourceResult::ok([
            'data' => array_map(
                fn (Model $record): array => ($linked ? [FilamentActionRunner::relatedKeyName($related::getRelationshipName(), $record) => $record->getAttribute('filament_pivot_key')] : [])
                    + $this->row($record, $fields, [$found => true] + array_fill_keys($this->fields->columnsOn($table, $record, $fields), true)),
                $paginator->items(),
            ),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /** @param class-string<resource> $resource */
    protected function get(string $resource, ToolCall $call): SourceResult
    {
        $fields = $this->fields($call);
        $key = $call->argument(self::keyName($resource));

        // Through the resource's own query, so a record it does not show is
        // not found, the same answer as one that does not exist.
        $record = FilamentActionRunner::record($resource, $key, fn (Builder $query): Builder => $query->with($this->relations($query->getModel(), $fields)));

        if ($record === null) {
            return FilamentActionRunner::notFound();
        }

        // A resource with a view or edit page shows a record at its URL,
        // through the query above. One without either shows it only as a
        // row of its table, so a record the table's query hides from this
        // person is one the panel never shows them.
        $pages = $resource::getPages();

        if (! isset($pages['view']) && ! isset($pages['edit'])) {
            $query = $this->actions->tableQuery($resource);

            if ($query instanceof SourceResult) {
                return $query;
            }

            if (! $query->whereKey($record->getKey())->exists()) {
                return FilamentActionRunner::notFound();
            }
        }

        $resource::authorizeView($record);

        $row = $this->shownRow($resource, $record, $fields, [self::keyName($resource) => true]);

        return $row instanceof SourceResult ? $row : SourceResult::ok(['data' => $row]);
    }

    /**
     * The fields of a record as the panel shows them to this person: the
     * ones it shows, and for one inside a repeatable entry the items it
     * shows, read from the record its page holds.
     *
     * @param  class-string<resource>  $resource
     * @param  list<string>  $fields
     * @param  array<string, true>  $always  the fields shown whatever the page says
     * @return array<string, mixed>|SourceResult
     */
    protected function shownRow(string $resource, Model $record, array $fields, array $always = []): array|SourceResult
    {
        $infolist = $this->fields->hasInfolist($resource);

        try {
            $page = $this->actions->recordPage($resource, $record, $infolist);
        } catch (Throwable $exception) {
            // A page that needs more than a call can give it, or that one of
            // its own closures breaks. Nothing it would have decided is
            // sent, and the record is still the person's to read.
            $this->exceptions->report($exception);

            return $this->row($record, $fields, $always + $this->fields->shownToAll($resource, $fields));
        }

        if ($page instanceof SourceResult) {
            return $page;
        }

        if ($page instanceof ViewRecord) {
            // What the page worked out as it found the record, such as a
            // count, is on its own copy alone. What the model keeps out of
            // output stays out, whatever the page makes visible on it.
            $held = $page->getRecord()->makeHidden($record->getHidden());

            if ($record->getVisible() !== []) {
                $held->setVisible($record->getVisible());
            }

            $record = $held->loadMissing($this->relations($held, $fields));
        }

        $shown = [];

        if ($infolist) {
            $shown = $this->fields->shownEntries($this->fields->infolist($resource, $page, $record), $fields);
        } elseif ($page instanceof ListRecords) {
            $table = $this->fields->table($resource, $page);
            $shown = array_fill_keys($this->fields->columnsOn($table, $record, array_values(array_intersect($this->fields->columns($table), $fields))), true);
        }

        return $this->row($record, $fields, $always + $shown);
    }

    /**
     * @param  class-string<resource>  $resource
     */
    protected function subject(FilamentTarget|FilamentActionTarget $target, string $resource, ToolCall $call): SourceResult
    {
        $keyName = self::keyName($resource);
        $keyField = $call->definition->input->get($keyName);
        $record = null;

        // A tool that takes no record, such as a create, names only what the
        // arguments say, and so does a relation manager's action, whose
        // record is a related one the resource's title does not name.
        if ($keyField !== null && in_array('filament:key', $keyField->origin, true) && ! ($target instanceof FilamentActionTarget && $target->relation !== null)) {
            $key = $call->argument($keyName);
            $row = $target instanceof FilamentActionTarget && $target->page === 'table';
            $record = $row && (is_int($key) || is_string($key))
                ? $this->actions->tableRecord($resource, $key, $call)
                : FilamentActionRunner::record($resource, $key);

            if (! $record instanceof Model) {
                return $record ?? FilamentActionRunner::notFound();
            }

            // Where the call itself finds the record: an action's page, and
            // for a read, the record's page or, without one, the table.
            $pages = $resource::getPages();
            $page = $target instanceof FilamentActionTarget
                ? $target->page
                : (isset($pages['view']) || isset($pages['edit']) ? 'view' : 'table');

            if ($row) {
                // Found as the table's row, which is all the call asks.
            } elseif ($page === 'table') {
                $query = $this->actions->tableQuery($resource);

                if ($query instanceof SourceResult) {
                    return $query;
                }

                if (! $query->whereKey($record->getKey())->exists()) {
                    return FilamentActionRunner::notFound();
                }
            } elseif ($page === 'edit') {
                $resource::authorizeEdit($record);
            } elseif (($class = FilamentActionRunner::pageClass($resource, $page)) !== null && is_subclass_of($class, ManageRelatedRecords::class)) {
                // A page of related records asks its own question of the record.
                if (! $class::canAccess(['record' => $record])) {
                    throw new AuthorizationException;
                }
            } else {
                $resource::authorizeView($record);
            }
        }

        $subject = [];
        $titleAttribute = $resource::getRecordTitleAttribute();

        // Withheld by its path in the answer, or by its name alone.
        $withheld = array_values(array_filter($this->withheld($resource, $target), 'is_string'));
        $isWithheld = fn (string $field): bool => $this->redactor->isFieldWithheld($field, $withheld, 'data');

        // Keyed by the attribute it comes from, so a redacted title leaves
        // the preview the way the field itself would, and one the model or
        // the page hides is left out as it is of an answer. Without one,
        // Filament's title is the model's label, which names no record.
        if ($record !== null && $titleAttribute !== null
            && ! self::hides($record, $titleAttribute)
            && ! $isWithheld($titleAttribute)
            && $this->showsTitle($resource, $record, $titleAttribute)) {
            $title = $resource::getRecordTitle($record);
            $subject[$titleAttribute] = trim(strip_tags($title instanceof Htmlable ? $title->toHtml() : (string) $title));
        }

        $fromRecord = [];

        foreach ($target->preview as $field) {
            $input = $call->definition->input->get($field);

            if ($input !== null && in_array('filament:form', $input->origin, true)) {
                $subject[$field] = $call->visibleArguments()[$field] ?? null;
            } elseif ($record !== null && ! $isWithheld($field)) {
                $fromRecord[] = $field;
            }
        }

        if ($record !== null && $fromRecord !== []) {
            $record->loadMissing($this->relations($record, $fromRecord));
            $row = $this->shownRow($resource, $record, $fromRecord);

            // What the page would not show this person, the preview leaves
            // out, and so with all of it when they may not open the page.
            if (is_array($row)) {
                $subject = [...$subject, ...$this->redactor->remove($row, $withheld, 'data')];
            }
        }

        return SourceResult::ok(['subject' => $subject]);
    }

    /**
     * Whether a confirmation may name the record by its title. A panel names
     * it so in a page's heading, whatever its fields say; an agent is told
     * only what the resource shows this person under that name, or nothing
     * where it shows something else there. One it has no field for is the
     * panel's word alone.
     *
     * @param  class-string<resource>  $resource
     */
    protected function showsTitle(string $resource, Model $record, string $attribute): bool
    {
        $read = $this->fields->read($resource, 'get');

        if (! in_array($attribute, $read['asked'], true)) {
            return ! isset($read['omitted'][$attribute]);
        }

        $row = $this->shownRow($resource, $record, [$attribute]);

        return is_array($row) && array_key_exists($attribute, $row);
    }

    /**
     * The resource's own `withhold`, read when called, as `security.withhold`
     * is, and what its attributes withhold, as compiled into the target.
     *
     * @return array<array-key, mixed>
     */
    protected function withheld(string $resource, FilamentTarget|FilamentActionTarget $target): array
    {
        $entry = $this->config->array('mcp-bridge.sources.filament.resources', [])[$resource] ?? null;

        return [...(is_array($entry) && is_array($entry['withhold'] ?? null) ? $entry['withhold'] : []), ...$target->withhold];
    }

    /** @return list<string> */
    protected function fields(ToolCall $call): array
    {
        return $call->definition->output->fields ?? [];
    }

    /**
     * The relations the fields walk through, loaded with the page rather
     * than once per row, and so that an application that forbids lazy
     * loading still answers.
     *
     * @param  list<string>  $fields
     * @return list<string>
     */
    protected function relations(Model $model, array $fields): array
    {
        $relations = [];

        foreach ($fields as $field) {
            $segments = explode('.', $field);
            array_pop($segments);

            $path = [];
            $current = $model;

            foreach ($segments as $segment) {
                if (! $current->isRelation($segment)) {
                    break;
                }

                $relation = $current->{$segment}();

                if (! $relation instanceof Relation) {
                    break;
                }

                $path[] = $segment;
                $current = $relation->getRelated();
            }

            if ($path !== []) {
                $relations[] = implode('.', $path);
            }
        }

        return array_values(array_unique($relations));
    }

    /**
     * The fields this person is shown. One they are not is absent rather
     * than null, which would say the record has no value there.
     *
     * @param  list<string>  $fields
     * @param  array<string, bool|array<array-key, mixed>>  $shown
     * @return array<string, mixed>
     */
    protected function row(Model $record, array $fields, array $shown): array
    {
        $row = [];

        foreach ($fields as $field) {
            if (isset($shown[$field])) {
                $row[$field] = $this->showing($this->value($record, explode('.', $field), $shown[$field]), $shown[$field]);
            }
        }

        return $row;
    }

    /**
     * A value with the items this person is not shown blanked in place:
     * the fields of a repeatable entry are lists side by side, and dropping
     * an item from one would match it to another item's in the next. Items
     * that cannot be matched to their answers are not sent at all.
     */
    protected function showing(mixed $value, mixed $shown): mixed
    {
        return match (true) {
            $shown === true => $value,
            is_array($shown) && is_array($value) && count($shown) === count($value) => array_map($this->showing(...), array_values($value), array_values($shown)),
            default => null,
        };
    }

    /** Whether the model's `$hidden` or `$visible` keeps the attribute out of what it gives out. */
    public static function hides(Model $model, string $attribute): bool
    {
        $visible = $model->getVisible();

        return in_array($attribute, $model->getHidden(), true) || ($visible !== [] && ! in_array($attribute, $visible, true));
    }

    /**
     * One dotted field, walked the way Filament walks a column name: through
     * relations, across every record of a to-many one, and into an array
     * cast, whose lists only a repeatable entry walks. A model's `$hidden` is
     * its word that an attribute is not for output, and a column does not
     * overrule it.
     *
     * @param  list<string>  $segments
     * @param  mixed  $shown  what is shown of it: one answer per item in a repeatable entry
     */
    protected function value(mixed $value, array $segments, mixed $shown = true): mixed
    {
        foreach ($segments as $index => $segment) {
            if ($value instanceof Collection || (is_array($shown) && is_array($value) && array_is_list($value))) {
                $rest = array_slice($segments, $index);
                $items = $value instanceof Collection ? $value->values()->all() : $value;

                return array_map(fn (mixed $item, int $at): mixed => $this->value($item, $rest, is_array($shown) ? $shown[$at] ?? null : $shown), $items, array_keys($items));
            }

            if ($value instanceof Model) {
                if (self::hides($value, $segment)) {
                    return null;
                }

                $value = $value->getAttribute($segment);

                continue;
            }

            $value = is_array($value) ? ($value[$segment] ?? null) : null;
        }

        // A name that ends on a relation would send whole related records,
        // every attribute the table never showed, so it sends nothing.
        if ($value instanceof Model) {
            return null;
        }

        if ($value instanceof Collection) {
            return $value->map(fn (mixed $item): mixed => $this->value($item, []))->values()->all();
        }

        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof JsonSerializable => $value->jsonSerialize(),
            $value instanceof Arrayable => $value->toArray(),
            default => $value,
        };
    }

    protected function restore(Guard $guard, ?Authenticatable $previous): void
    {
        if ($previous !== null) {
            $guard->setUser($previous);

            return;
        }

        if (method_exists($guard, 'forgetUser')) {
            $guard->forgetUser();
        }
    }
}
