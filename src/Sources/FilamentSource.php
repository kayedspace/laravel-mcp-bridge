<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Sources;

use Closure;
use Filament\Panel;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Resources\Resource;
use Illuminate\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\Paginate;
use KayedSpace\McpBridge\Audit\Redactor;
use KayedSpace\McpBridge\Contracts\PreviewsCalls;
use KayedSpace\McpBridge\Contracts\ResolvesTenant;
use KayedSpace\McpBridge\Contracts\Source;
use KayedSpace\McpBridge\Data\Declared;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\FilamentActionTarget;
use KayedSpace\McpBridge\Data\FilamentRelationTarget;
use KayedSpace\McpBridge\Data\FilamentTarget;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\Refusal;
use KayedSpace\McpBridge\Data\Safety;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Data\Wire;
use KayedSpace\McpBridge\Discovery\AttributeReader;
use KayedSpace\McpBridge\Discovery\Declarations;
use KayedSpace\McpBridge\Discovery\FilamentActionReader;
use KayedSpace\McpBridge\Discovery\FilamentFieldReader;
use KayedSpace\McpBridge\Discovery\ToolNamer;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Query\QueryDefinition;
use KayedSpace\McpBridge\Query\QuerySchema;
use KayedSpace\McpBridge\Schema\FormRequestReader;
use KayedSpace\McpBridge\Security\AuthorityRequirement;
use KayedSpace\McpBridge\Security\PolicyRequirement;
use KayedSpace\McpBridge\Support\ReadsAttributes;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

/**
 * Filament resources as read tools: a list and a get per configured
 * resource, answering what the resource's table and infolist show to the
 * same person in the panel. Beside them, a list of what one record is
 * related to, per relation manager listed, and the resource's actions as
 * change tools, one per action listed, run through the page that offers it.
 *
 * A resource's exposure and authority are written one resource at a time,
 * in configuration or as attributes on the resource class, which is where
 * a modular application keeps them: each attribute is the form of one
 * setting, and the two combine as a route's attributes and its entry do.
 * What a resource also carries is its own query and its own policy checks,
 * and the tools go through both on every call.
 *
 * The fields are read once, from the table's columns and the infolist's
 * entries, and stored as names. Which of them a person sees is Filament's
 * to say, so it is asked on every call and never guessed at here. A value
 * Filament computes with a closure is left out, since its name would answer
 * with something the page does not show.
 *
 * @phpstan-import-type FieldArray from Field
 */
class FilamentSource implements PreviewsCalls, Source
{
    use ReadsAttributes;

    /** @var array<string, string> what each resource's tools are named for, set per discovery */
    protected array $nouns = [];

    /** @var array<string, array{declarations: Declarations, settings: array<array-key, mixed>, actions: array<string, array<array-key, mixed>>}> each resource's attributes, read once */
    protected array $resourceAttributes = [];

    /** @var array<string, array{settings: array<string, array<array-key, mixed>>, beside: list<non-empty-list<string>>}> what the attributes say of each resource's actions, read once */
    protected array $declaredActions = [];

    public function __construct(
        protected ToolNamer $namer,
        protected QuerySchema $queries,
        protected FilamentExecutor $executor,
        protected Repository $config,
        protected FilamentActionReader $actions,
        protected FormRequestReader $requests,
        protected Redactor $redactor,
        protected PolicyRequirement $policies,
        protected AttributeReader $attributes,
        protected FilamentFieldReader $fields,
        protected AuthorityRequirement $authority,
    ) {}

    public function key(): string
    {
        return 'filament';
    }

    /**
     * Read inside `schema.context`, as rules are: the manifest compiles with
     * nobody signed in and no tenant, and a table, infolist or form that
     * reads settings or the database finds the state the application
     * starts there. A resource that still cannot be read costs its own
     * tools, never the build.
     */
    public function discover(): iterable
    {
        return $this->requests->inContext(fn (): array => $this->candidates());
    }

    /** @return list<ToolCandidate> */
    protected function candidates(): array
    {
        $candidates = [];
        $servings = $this->servings();
        $this->nouns = $this->nouns($servings);
        // Switched off by class, wherever the class is served.
        $excluded = array_values(array_unique(array_map(
            fn (array $serving): string => $serving['resource'],
            array_filter($servings, fn (array $serving): bool => $serving['reads'] && $this->excluded($this->settings($serving['resource']))),
        )));

        foreach ($servings as $key => $serving) {
            if (! $serving['reads'] || in_array($serving['resource'], $excluded, true)) {
                continue;
            }

            foreach (['list', 'get'] as $operation) {
                $candidate = $this->candidate($key, $serving['resource'], $serving['panel'], $this->settings($serving['resource']), $operation, $serving['listed']);

                $candidates[$candidate->id] = $candidate;
            }
        }

        $entries = [];
        $configured = $this->configuredActions();

        foreach ($servings as $key => $serving) {
            $resource = $serving['resource'];

            foreach ($configured[$resource] ?? [] as $entry => $settings) {
                $entries[$key][$entry] = [$settings, true];
            }

            if (! $serving['reads'] || ! $this->exposesAll($serving['panel']) || in_array($resource, $excluded, true) || ! is_subclass_of($resource, Resource::class)) {
                continue;
            }

            $offered = $this->actions->offered($resource, $excluded, $serving['panel']);

            foreach ($offered['entries'] as $entry) {
                $entries[$key][$entry] ??= [$this->declaredActions($resource)['settings'][$entry] ?? [], false];
            }

            // A page whose actions cannot be listed serves none of
            // them, and says so rather than going quiet.
            foreach ($offered['problems'] as $page => $message) {
                $candidates["filament:{$key}:{$page}:*"] = new ToolCandidate(
                    source: $this->key(),
                    id: "filament:{$key}:{$page}:*",
                    target: new FilamentActionTarget($resource, $serving['panel']?->getId() ?? '', $page, '*'),
                    meta: ['opted_in' => true, 'ignored' => false, 'listed' => false, 'class' => $resource, 'operation' => 'page', 'page' => $page, 'problems' => [
                        "has a [{$page}] page whose actions cannot be listed without a request, so none of them is served: {$message}",
                    ]],
                );
            }

            foreach ($this->unmatched((string) $key, $resource, $serving['panel'], $configured[$resource] ?? [], $offered, $excluded) as $candidate) {
                $candidates[$candidate->id] = $candidate;
            }
        }

        $actions = [];
        // The input each relationship's row key goes to, by resource and
        // relationship, where an action served takes one.
        $rowKeys = [];

        foreach ($entries as $key => $list) {
            foreach ($list as $entry => [$settings, $listed]) {
                $actions[] = $candidate = $this->actionCandidate((string) $key, $servings[$key]['resource'], $servings[$key]['panel'], $entry, $settings, $listed);
                ['related' => $row, 'relation' => $relation, 'excluded' => $switchedOff, 'problems' => $problems] = $candidate->meta;

                if (is_array($row) && is_string($relation) && $switchedOff === false && $problems === [] && $this->authority->refusals($this->key(), $candidate) === []) {
                    $rowKeys[$key][$relation] = true;
                }
            }
        }

        // Grouped by the name each would take, so one name is one tool.
        $named = [];

        foreach ($this->relationEntriesServed($servings, $excluded) as $key => $list) {
            foreach ($list as $entry => $listed) {
                $candidate = $this->relationCandidate((string) $key, $servings[$key]['resource'], $servings[$key]['panel'], $entry, $listed, $rowKeys[$key] ?? []);

                $named[$candidate->suggestedName ?? $candidate->id][] = $candidate;
            }
        }

        foreach ($actions as $candidate) {
            $named[$candidate->suggestedName ?? $candidate->id][] = $candidate;
        }

        foreach ($named as $group) {
            foreach ($this->served($group) as $candidate) {
                $candidates[$candidate->id] = $candidate;
            }
        }

        ksort($candidates);

        return array_values($candidates);
    }

    /**
     * The entries that switch off an action or a list no page of the
     * resource has, such as a mistyped one: what they were meant for is
     * served, so the lint says so rather than nobody.
     *
     * @param  array<string, array<array-key, mixed>>  $actions  the resource's action entries, each with its settings
     * @param  array{entries: list<string>, problems: array<string, string>}  $offered  what `expose = all` found on its pages
     * @param  list<string>  $excluded  the resources whose tools are switched off
     * @return list<ToolCandidate>
     */
    protected function unmatched(string $serving, string $resource, ?Panel $panel, array $actions, array $offered, array $excluded): array
    {
        $isUnmatched = function (string $entry) use ($resource, $panel, $offered, $excluded): bool {
            [$page, $relation, $action] = [...explode(':', $entry), '', ''];

            // Not one of a page that could not be read, or of records whose
            // own resource is switched off: neither was looked for.
            return ! in_array($entry, $offered['entries'], true)
                && ! isset($offered['problems'][$page === 'table' ? 'index' : $page])
                && ! in_array(FilamentActionRunner::relatedResource($resource, $page, $action === '' ? null : $relation, $panel), $excluded, true);
        };
        $isExcluded = fn (array $settings): bool => $this->excluded($settings);
        $tables = $this->relationTables($resource);
        $lists = array_diff_key(array_filter($this->entries('relations')[$resource] ?? [], $isExcluded), $tables);

        /** @var class-string $resource */
        return array_map(function (string $entry) use ($serving, $resource, $panel): ToolCandidate {
            [$page, $name] = [...explode(':', $entry, 2), ''];

            return new ToolCandidate(
                source: $this->key(),
                id: "filament:{$serving}:{$entry}",
                target: new FilamentActionTarget($resource, $panel?->getId() ?? '', $page, $name),
                meta: ['opted_in' => true, 'ignored' => false, 'listed' => false, 'class' => $resource, 'operation' => 'excluded', 'page' => $page, 'problems' => [
                    "excludes [{$entry}], which its pages do not have, so nothing is switched off",
                ]],
            );
        }, [
            ...array_filter(array_keys(array_filter($actions, $isExcluded)), $isUnmatched),
            ...array_keys($lists),
        ]);
    }

    /**
     * Every resource served, once per panel it is served through, and
     * whether somebody named it. The first panel a resource is served
     * through keeps the key it always had, the class, so its tools keep
     * their ids; each further panel adds its id after an `@`.
     *
     * `reads` is false for a class that only `actions` or `relations` names,
     * which gets no list and no get.
     *
     * @return array<string, array{resource: string, panel: Panel|null, listed: bool, reads: bool}>
     */
    protected function servings(): array
    {
        $servings = [];
        $serve = function (string $resource, bool $listed, bool $reads, ?Panel $only = null) use (&$servings): void {
            $panels = $this->executor->panelsFor($resource);
            $first = array_key_first($panels);

            // No panel at all is still one serving, which its refusal explains.
            foreach ($panels === [] ? ['' => null] : $panels as $id => $panel) {
                if ($only !== null && $panel !== $only) {
                    continue;
                }

                $key = $id === $first || $panels === [] ? $resource : "{$resource}@{$id}";
                $servings[$key] ??= ['resource' => $resource, 'panel' => $panel, 'listed' => $listed, 'reads' => $reads];
                $servings[$key]['reads'] = $servings[$key]['reads'] || $reads;
            }
        };

        foreach (array_keys($this->configured()) as $resource) {
            $serve($resource, true, true);
        }

        foreach ($this->executor->panels() as $panel) {
            if ($this->exposesAll($panel)) {
                foreach ($panel->getResources() as $resource) {
                    $serve($resource, false, true, $panel);
                }
            }
        }

        foreach ([...array_keys($this->configuredActions()), ...array_keys($this->configuredRelations())] as $resource) {
            $serve($resource, true, false);
        }

        return $servings;
    }

    /**
     * Which of the actions that want one name are served. One somebody
     * listed is served as listed, and two listed ones collide as they
     * always have. Among those `expose = all` found, the one a page shows
     * most prominently wins, from those that can run: the edit page's,
     * then the view page's, the create page's, the table's, the list
     * page's header and last a page that manages related records. A list of
     * related records is the view page's first, which more people may open
     * than may edit the record. An entry carrying `exclude` takes the name
     * out rather than handing it to the next page's action.
     *
     * @param  list<ToolCandidate>  $group
     * @return list<ToolCandidate>
     */
    protected function served(array $group): array
    {
        $listed = array_values(array_filter($group, fn (ToolCandidate $candidate): bool => ($candidate->meta['listed'] ?? false) === true && ($candidate->meta['excluded'] ?? false) !== true));

        if ($listed !== []) {
            return $listed;
        }

        // A page that manages related records comes after every other.
        $order = ['edit' => 0, 'view' => 1, 'create' => 2, 'table' => 3, 'index' => 4];
        $rank = fn (ToolCandidate $candidate): array => [
            ($candidate->meta['problems'] ?? []) === [] ? 0 : 1,
            match (true) {
                ! is_string($page = $candidate->meta['page'] ?? null) => 5,
                $page === 'view' && $candidate->target instanceof FilamentRelationTarget => -1,
                default => $order[$page] ?? 5,
            },
        ];

        usort($group, fn (ToolCandidate $a, ToolCandidate $b): int => $rank($a) <=> $rank($b));

        return isset($group[0]) && ($group[0]->meta['excluded'] ?? false) !== true ? [$group[0]] : [];
    }

    /**
     * What each serving's tools are named for: its model, unless, under
     * `expose = all`, another resource here shows the same model, when a
     * resource named for something else is named for itself, so both are
     * served. Listed resources keep the names they have always had. Two
     * resources share a model only when their names carry the same word.
     *
     * @param  array<string, array{resource: string, panel: Panel|null, listed: bool, reads: bool}>  $servings
     * @return array<string, string>
     */
    protected function nouns(array $servings): array
    {
        $models = [];
        $words = [];

        foreach ($servings as $key => $serving) {
            if (is_subclass_of($serving['resource'], Resource::class)) {
                try {
                    $models[$key] = $serving['resource']::getModel();
                    $words[$key] = $this->word($serving['panel']);
                } catch (Throwable) {
                    // Refused when its candidate is read.
                }
            }
        }

        $nouns = [];

        foreach ($models as $key => $model) {
            $own = Str::beforeLast(class_basename($servings[$key]['resource']), 'Resource');
            $shared = count(array_filter(
                array_keys($models, $model, true),
                fn (int|string $other): bool => $words[$other] === $words[$key],
            )) > 1;
            $noun = $this->exposesAll($servings[$key]['panel']) && $shared && $own !== '' && $own !== class_basename($model) ? $own : $model;

            $nouns[$key] = $words[$key] === '' ? $noun : $words[$key].class_basename($noun);
        }

        return $nouns;
    }

    /**
     * The word a panel's tool names carry before the model: its entry's
     * `prefix` when it has one, else its id for a panel named after the
     * first, always and not only on a clash, so two panels that each show
     * orders both get their tools and adding a panel renames nothing. The
     * first panel, and a panel only a resource's entry names, carry none,
     * which keeps the names they had before a list could be given.
     */
    protected function word(?Panel $panel): string
    {
        if ($panel === null) {
            return '';
        }

        $own = $this->executor->panelEntries()[$panel->getId()] ?? [];

        if (array_key_exists('prefix', $own)) {
            return is_string($own['prefix']) ? Str::studly($own['prefix']) : '';
        }

        return (int) array_search($panel, $this->executor->panels(), true) > 0 ? Str::studly($panel->getId()) : '';
    }

    /**
     * The groups a panel's entry puts each of its tools in, beside those the
     * resource declares, so a server that claims the group takes the panel.
     *
     * @return list<string>
     */
    protected function panelGroups(?Panel $panel): array
    {
        $own = $panel === null ? [] : ($this->executor->panelEntries()[$panel->getId()] ?? []);

        return $this->strings(is_string($own['group'] ?? null) ? [$own['group']] : ($own['group'] ?? null));
    }

    /**
     * The rate limit a panel's own entry gives a tool of one kind, which an
     * entry or an attribute of the tool still beats. Null when the panel
     * sets none, and the source's limit applies as it always has; false
     * when what it sets is neither a rate nor a rate for `read` and `write`.
     */
    protected function panelRateLimit(?Panel $panel, string $kind): string|false|null
    {
        $own = $panel === null ? [] : ($this->executor->panelEntries()[$panel->getId()] ?? []);
        $limit = $own['rate_limit'] ?? null;

        if (is_array($limit)) {
            if (array_diff(array_keys($limit), ['read', 'write']) !== []) {
                return false;
            }

            $limit = $limit[$kind] ?? null;
        }

        return match (true) {
            $limit === null || $limit === '' => null,
            is_string($limit) => $limit,
            default => false,
        };
    }

    protected function exposesAll(?Panel $panel): bool
    {
        // Anything but `all` is the listed default, so a typo never widens,
        // in a panel's own entry as in the source's.
        return $this->executor->setting($panel, 'expose') === 'all';
    }

    /** @param array<array-key, mixed> $settings */
    protected function excluded(array $settings): bool
    {
        return ($settings['exclude'] ?? false) === true;
    }

    /**
     * Under `expose = all`, the authority an entry does not name itself:
     * the scope for its kind, and an ability. With `authority = policy` the
     * ability is the model policy's, written as the `can:` middleware writes
     * one; with `authority = resource` it asks the resource, as the panel
     * does before it shows it. Unset or unanswered, the tool is refused with
     * the setting or the method it lacks.
     *
     * @param  array<array-key, mixed>  $settings
     * @return array{0: array<array-key, mixed>, 1: list<string>}
     */
    protected function defaultAuthority(string $resource, array $settings, string $kind, string $ability, string $id, ?Panel $panel): array
    {
        if (! $this->exposesAll($panel) || ! is_subclass_of($resource, Resource::class)) {
            return [$settings, []];
        }

        $problems = [];

        if ($this->strings($settings['scopes'] ?? null) === []) {
            $scope = $this->executor->setting($panel, "scopes.{$kind}");

            if (is_string($scope) && $scope !== '') {
                $settings['scopes'] = [$scope];
            } else {
                $problems[] = "takes its scope from sources.filament.scopes.{$kind}, which is not set";
            }
        }

        if ($this->strings($settings['abilities'] ?? null) === []) {
            $asked = [[$resource, $ability]];

            // Who may see tasks has not been given leave to see whose they
            // are, so each resource it is nested under answers as well.
            foreach (FilamentActionRunner::parents($resource) as $parent) {
                $asked[] = [$parent['resource'], 'viewAny'];
            }

            $answers = array_map(fn (array $asks): array => $this->answer($asks[0], $asks[1], $id, $panel), $asked);
            $unanswered = array_values(array_filter(array_column($answers, 1)));
            $problems = [...$problems, ...$unanswered];

            if ($unanswered === []) {
                $settings['abilities'] = array_column($answers, 0);
            }
        }

        return [$settings, $problems];
    }

    /**
     * The ability that answers for an operation on a resource, or why
     * nothing does.
     *
     * @param  class-string<resource>  $resource
     * @return array{0: string, 1: string|null}
     */
    protected function answer(string $resource, string $ability, string $id, ?Panel $panel): array
    {
        if ($this->fromResource($panel)) {
            return [($ability === 'create' ? FilamentExecutor::CREATE : FilamentExecutor::ACCESS).",{$resource}", $this->unanswered($resource, $ability, $id)];
        }

        $model = $resource::getModel();

        return ["{$ability},{$model}", $this->policies->silentOn($model, $ability, $id) === null
            ? null
            : "takes its ability from the [{$ability}] method of [{$model}]'s policy, which has none: write the policy method, or give the entry its own abilities"];
    }

    protected function fromResource(?Panel $panel): bool
    {
        // Anything but `resource` is the policy default, so a typo never
        // changes who is asked.
        return $this->executor->setting($panel, 'authority') === 'resource';
    }

    /**
     * Why the resource cannot answer for an operation, or null when it can:
     * through its model policy's method, or through an override of its own.
     * With neither, Filament lets in everyone who enters the panel, and a
     * tool behind that answer would be authorised by nobody.
     *
     * @param  class-string<resource>  $resource
     */
    protected function unanswered(string $resource, string $ability, string $id): ?string
    {
        $overrides = [
            'viewAny' => ['canAccess', 'canViewAny', 'getViewAnyAuthorizationResponse', 'getAuthorizationResponse'],
            'create' => ['canCreate', 'getCreateAuthorizationResponse', 'getAuthorizationResponse'],
        ];

        $answers = function (string $operation) use ($resource, $overrides, $id): bool {
            foreach ($overrides[$operation] as $method) {
                if (method_exists($resource, $method) && (new ReflectionMethod($resource, $method))->getDeclaringClass()->getName() !== Resource::class) {
                    return true;
                }
            }

            // A resource that skips authorization never asks its policy.
            return ! $resource::shouldSkipAuthorization()
                && $this->policies->silentOn($resource::getModel(), $operation, $id) === null;
        };

        foreach ($ability === 'create' ? ['viewAny', 'create'] : ['viewAny'] as $operation) {
            if (! $answers($operation)) {
                return "takes its authority from the resource, which has no answer of its own for [{$operation}]: it overrides none of "
                    .implode(', ', array_map(fn (string $method): string => "{$method}()", $overrides[$operation]))
                    .' and ['.$resource::getModel()."]'s policy has no [{$operation}] method, so Filament lets in everyone who enters the panel: write one of them, or give the entry its own abilities";
            }
        }

        return null;
    }

    public function schema(ToolCandidate $candidate): InputSchema
    {
        $operation = $candidate->meta['operation'] ?? null;
        $parents = array_map(fn (array $parent): Field => new Field(
            path: $parent['name'],
            type: $parent['type'] === 'int' ? FieldType::Integer : FieldType::String,
            required: true,
            description: "Which {$parent['parent']} the {$parent['child']} belongs to.",
            wire: new Wire(in: WireIn::Body, name: $parent['name']),
            origin: ['filament:parent'],
        ), $this->parents($candidate));

        $relation = is_string($candidate->meta['relation'] ?? null) ? $candidate->meta['relation'] : null;

        if ($operation === 'list' || $operation === 'relation') {
            $max = $this->config->integer('mcp-bridge.output.max_items', 25);

            // The same paging a model list offers, so `page` and `per_page`
            // mean one thing whichever source a list came from.
            $schema = $this->queries->forDefinition(
                new QueryDefinition(pagination: new Paginate(perPage: min(15, $max), max: $max)),
                $max,
            );

            $schema = InputSchema::empty()->with(...$parents, ...array_values($schema->fields), ...$this->tableFields($candidate));

            if ($operation === 'list') {
                return $schema;
            }
        }

        $schema ??= InputSchema::empty()->with(...$parents);
        $key = $candidate->meta['key'] ?? null;

        if (! is_string($key) || $key === '') {
            return InputSchema::empty();
        }

        $label = is_string($candidate->meta['label'] ?? null) ? $candidate->meta['label'] : 'record';

        // A create, or an action from the list page, names no record.
        if (($candidate->meta['record'] ?? true) !== false) {
            $schema = $schema->with(new Field(
                path: $key,
                type: ($candidate->meta['key_type'] ?? null) === 'int' ? FieldType::Integer : FieldType::String,
                required: true,
                description: 'Which '.$label.match (true) {
                    $operation === 'relation' => " whose {$relation} to list.",
                    $relation !== null => " whose {$relation} to act on.",
                    $operation === 'action' => ' to run the action on.',
                    default => ' to read.',
                },
                wire: new Wire(in: WireIn::Body, name: $key),
                origin: ['filament:key'],
            ));
        }

        $related = $candidate->meta['related'] ?? null;

        if (is_array($related) && is_string($related['name'] ?? null)) {
            $schema = $schema->with(new Field(
                path: $related['name'],
                type: ($related['type'] ?? null) === 'int' ? FieldType::Integer : FieldType::String,
                required: true,
                description: 'Which of its '.($relation ?? 'related records').' to run the action on.',
                wire: new Wire(in: WireIn::Body, name: $related['name']),
                origin: ['filament:related'],
            ));
        }

        if ($operation === 'action') {
            $schema = $schema->with(...$this->tableFields($candidate));
        }

        $fields = $operation === 'action' ? ($candidate->meta['fields'] ?? []) : [];
        // Each field whose choices the form works out, as options_for names
        // it: a Repeater item's with `*` for the item, and one of a form
        // built per record under `data`.
        $asked = $operation === 'action' ? $this->strings($candidate->meta['options'] ?? null) : [];

        $searching = false;

        foreach (is_array($fields) ? $fields : [] as $read) {
            /** @var FieldArray $read written by the action reader, and only ever read back here */
            $field = Field::fromArray($read);

            $searched = in_array('filament:search', $field->origin, true);

            if (in_array($field->path, $asked, true)) {
                $field = $field->with(description: trim(($field->description ?? '').($searched
                    ? ' Its choices are found by searching: ask for them with '.ToolCall::OPTIONS_FOR.' and '.ToolCall::SEARCH.'.'
                    : ' Its choices depend on the answers before it: ask for them with '.ToolCall::OPTIONS_FOR.'.')));
            }

            $searching = $searching || $searched;

            $schema = $schema->with($field);
        }

        // One tool per action still: the same tool answers a field's choices
        // for the answers so far, so the agent chooses rather than guesses.
        if ($asked !== []) {
            $schema = $schema->with(new Field(
                path: ToolCall::OPTIONS_FOR,
                type: FieldType::String,
                description: 'Send this instead of running the action, to be answered with the choices this field offers for the answers sent with it, as the form in the panel would show them. Nothing runs and nothing is checked, so send only the answers you have.'
                    .(array_filter($asked, fn (string $path): bool => str_contains($path, '*')) === [] ? '' : ' A field of a list\'s items, named with *, is answered for each item sent.'),
                enum: $asked,
                origin: ['options'],
            ));
        }

        if (($candidate->meta['read_form'] ?? false) === true) {
            $schema = $schema->with(new Field(
                path: ToolCall::READ_FORM,
                type: FieldType::Boolean,
                description: 'Send true with '.(($candidate->meta['record'] ?? true) === false ? 'nothing else' : 'nothing but what names the record').', instead of running the action, to be answered with what its form holds now for each field you can change, as this tool takes it back. Nothing runs and nothing is saved. Read it before you change a list, which is replaced whole.',
                origin: ['filament:read_form'],
            ));
        }

        if ($searching) {
            $schema = $schema->with(new Field(
                path: ToolCall::SEARCH,
                type: FieldType::String,
                description: 'With '.ToolCall::OPTIONS_FOR.' on a field found by searching: the text to search for, as typed in the panel\'s search box. The answer lists the choices it shows, as many as the field offers.',
                origin: ['options'],
            ));
        }

        return $schema;
    }

    /**
     * The records a nested resource's are found under, as `schema()` asks
     * for each: the input that names it, and what it is and holds in words.
     *
     * @return list<array{name: string, type: string, parent: string, child: string}>
     */
    protected function parents(ToolCandidate $candidate): array
    {
        $resource = $candidate->meta['class'] ?? null;

        if (! is_string($resource) || ! is_subclass_of($resource, Resource::class)) {
            return [];
        }

        $parents = [];

        foreach (FilamentActionRunner::parents($resource) as ['input' => $input, 'resource' => $parent, 'child' => $child]) {
            $model = new ($parent::getModel());

            $parents[] = [
                'name' => $input,
                'type' => FilamentExecutor::keyName($parent) === $model->getKeyName() ? $model->getKeyType() : 'string',
                'parent' => $this->noun($parent),
                'child' => $this->noun($child),
            ];
        }

        return $parents;
    }

    /**
     * The list's table inputs, named as a person reads the table: `fields`
     * for the columns it shows, `search`, `sort`, `tab` and `filter`. The
     * table's own default applies to each one left out, as it does on the
     * page.
     *
     * @return list<Field>
     */
    protected function tableFields(ToolCandidate $candidate): array
    {
        $table = $candidate->meta['table'] ?? [];

        if (! is_array($table)) {
            return [];
        }

        $label = is_string($candidate->meta['relation'] ?? null) ? $candidate->meta['relation'] : ($candidate->meta['label'] ?? null);
        $label = is_string($label) ? $label : 'record';
        $fields = [];
        $columns = $this->strings($table['fields'] ?? null);

        if ($columns !== []) {
            $toggled = $this->strings($table['toggled'] ?? null);

            // One flat list, where a query endpoint's fieldsets are keyed by
            // resource: a table's columns already name their relations.
            $fields[] = new Field(
                path: 'fields',
                type: FieldType::Array,
                description: 'Return only these columns, beside the '.$columns[0].', which every row has. Without it, the columns the table shows by default'
                    .($toggled === [] ? '.' : ', which leaves out ['.implode(', ', $toggled).'] until asked for.')
                    .' A column this user may not see is refused by name, and one hidden on a record is left out of its row.',
                min: 1,
                wire: new Wire(in: WireIn::Body, name: 'fields'),
                origin: ['filament:table'],
            );
            $fields[] = new Field(path: 'fields.*', type: FieldType::String, enum: $columns, origin: ['filament:table']);
        }

        if (($table['search'] ?? false) === true) {
            $fields[] = new Field(path: 'search', type: FieldType::String, description: "Text to search the {$label} table for, as its search box does.", wire: new Wire(in: WireIn::Body, name: 'search'), origin: ['filament:table']);
        }

        $sorts = $this->strings($table['sorts'] ?? null);

        if ($sorts !== []) {
            $fields[] = new Field(
                path: 'sort',
                type: FieldType::String,
                description: 'One column to order by, as its header does; a leading - orders it descending. Without one, the table\'s own order.',
                enum: [...$sorts, ...array_map(fn (string $sort): string => "-{$sort}", $sorts)],
                wire: new Wire(in: WireIn::Body, name: 'sort'),
                origin: ['filament:table'],
            );
        }

        $tabs = $this->strings($table['tabs'] ?? null);

        if ($tabs !== []) {
            $fields[] = new Field(path: 'tab', type: FieldType::String, description: 'Which tab of the table to '.(($candidate->meta['operation'] ?? null) === 'action' ? 'find the row on' : 'read').". Without one, the first: [{$tabs[0]}].", enum: $tabs, wire: new Wire(in: WireIn::Body, name: 'tab'), origin: ['filament:tab']);
        }

        foreach (is_array($table['filters'] ?? null) ? $table['filters'] : [] as $field) {
            /** @var FieldArray $field written by the action reader, and only ever read back here */
            $fields[] = Field::fromArray($field);
        }

        return $fields;
    }

    public function validate(ToolCandidate $candidate): array
    {
        $problems = $candidate->meta['problems'] ?? [];

        return is_array($problems) && $problems !== []
            ? [new Refusal('MCP_BRIDGE_SOURCE_REFUSED', "[{$candidate->id}] ".implode('; ', array_filter($problems, 'is_string')).'.')]
            : [];
    }

    public function execute(ToolCall $call): SourceResult
    {
        return $this->executor->execute($call);
    }

    public function preview(ToolCall $call): SourceResult
    {
        return $this->executor->preview($call);
    }

    /**
     * The resources somebody named, each with its settings: those `resources`
     * lists, and those of the panel that opt themselves in with #[McpTool],
     * as a route does. A class listed with none is still a candidate, so the
     * refusal for its missing authority says what to add rather than the
     * resource vanishing.
     *
     * @return array<string, array<array-key, mixed>>
     */
    protected function configured(): array
    {
        $resources = array_keys($this->resourceEntries());

        foreach ($this->panelResources() as $resource) {
            if ($this->declaredOn($resource)['declarations']->optedIn()) {
                $resources[] = $resource;
            }
        }

        $configured = [];

        foreach (array_unique($resources) as $resource) {
            $configured[$resource] = $this->settings($resource);
        }

        return $configured;
    }

    /**
     * Every resource of the panels `sources.filament.panel` names: what
     * `expose = all` serves, and where a resource may declare itself.
     *
     * @return list<string>
     */
    protected function panelResources(): array
    {
        $resources = [];

        foreach ($this->executor->panels() as $panel) {
            $resources = [...$resources, ...array_values($panel->getResources())];
        }

        return array_values(array_unique($resources));
    }

    /**
     * `resources` as configured, each class with its entry.
     *
     * @return array<string, array<array-key, mixed>>
     */
    protected function resourceEntries(): array
    {
        $resources = [];

        foreach ($this->config->array('mcp-bridge.sources.filament.resources', []) as $key => $value) {
            [$class, $settings] = is_int($key) ? [$value, []] : [$key, $value];

            if (is_string($class) && $class !== '') {
                $resources[$class] = is_array($settings) ? $settings : [];
            }
        }

        return $resources;
    }

    /**
     * One resource's settings: its attributes with its `resources` entry
     * over them.
     *
     * @return array<array-key, mixed>
     */
    protected function settings(string $resource): array
    {
        return $this->merged($this->declaredOn($resource)['settings'], $this->resourceEntries()[$resource] ?? []);
    }

    /**
     * The actions that are tools, per resource class, each as
     * `<page>:<action>` with its own authority: those `actions` lists, and
     * those #[McpAction] declares for a resource of the panel or of
     * `resources`. A resource's read authority is never an action's: a
     * token that may read tickets has not been given leave to close them.
     *
     * @return array<string, array<string, array<array-key, mixed>>>
     */
    protected function configuredActions(): array
    {
        $actions = $this->entries('actions');
        $resources = [...$this->panelResources(), ...array_keys($this->resourceEntries()), ...array_keys($actions)];

        foreach (array_unique($resources) as $resource) {
            ['settings' => $declared, 'beside' => $beside] = $this->declaredActions($resource);
            $named = [...array_keys($actions[$resource] ?? []), ...array_keys($this->declaredOn($resource)['actions'])];

            // Served on one page, the first, unless an entry names another.
            foreach ($beside as $entries) {
                if (array_intersect($entries, $named) === []) {
                    $named[] = $entries[0];
                }
            }

            foreach ($named as $entry) {
                $actions[$resource][$entry] = $this->merged($declared[$entry] ?? [], $actions[$resource][$entry] ?? []);
            }
        }

        return $this->notExcluded($actions);
    }

    /**
     * What #[McpAction] says of a resource's actions: on the resource, over
     * what it says on the class that has the button, whose entry leaves out
     * what that class already says. `settings` is by full entry, for every
     * page that shows the button, so what was declared holds on whichever
     * page serves it. `beside` is each action such a class declares, as the
     * entries it may be served under.
     *
     * @return array{settings: array<string, array<array-key, mixed>>, beside: list<non-empty-list<string>>}
     */
    protected function declaredActions(string $resource): array
    {
        if (isset($this->declaredActions[$resource])) {
            return $this->declaredActions[$resource];
        }

        $settings = $this->declaredOn($resource)['actions'];
        $beside = [];

        foreach ($this->buttonClasses($resource) as [$class, $places]) {
            foreach ($this->declaredOn($class)['actions'] as $action => $declared) {
                // One that begins as an entry of this class does is whole, and
                // names the page it means. The list page has two beginnings.
                $begins = array_map(fn (string $place): string => "{$place}:", $places === ['index'] ? ['index', 'table'] : $places);
                $entries = Str::startsWith($action, $begins) ? [$action] : array_map(fn (string $place): string => "{$place}:{$action}", $places);

                foreach ($entries as $entry) {
                    $settings[$entry] = $this->merged($declared, $settings[$entry] ?? []);
                }

                // A relation manager no page shows has none.
                if ($entries !== []) {
                    $beside[] = $entries;
                }
            }
        }

        return $this->declaredActions[$resource] = ['settings' => $settings, 'beside' => $beside];
    }

    /**
     * The classes that have a resource's buttons, each with where its
     * entries begin: its pages, and its relation managers on the edit page
     * before the view page, where Filament shows them read-only.
     *
     * @return list<array{class-string, list<string>}>
     */
    protected function buttonClasses(string $resource): array
    {
        if (! is_subclass_of($resource, Resource::class)) {
            return [];
        }

        $classes = [];

        try {
            $pages = array_map(strval(...), array_keys($resource::getPages()));

            foreach ($pages as $page) {
                $class = FilamentActionRunner::pageClass($resource, $page);

                if ($class !== null) {
                    $classes[] = [$class, [$page]];
                }
            }

            $shown = array_values(array_intersect(['edit', 'view'], $pages));

            foreach (FilamentActionRunner::relationManagers($resource) as $relationship => $manager) {
                $classes[] = [FilamentActionRunner::managerClass($manager), array_map(fn (string $page): string => "{$page}:{$relationship}", $shown)];
            }
        } catch (Throwable) {
            // A resource whose pages cannot be listed is refused by its own tools.
        }

        return $classes;
    }

    /**
     * The attributes a page has beside its #[McpAction], which nothing reads
     * there, for the lint to name. A page that manages related records has a
     * list of its own to read them.
     *
     * @return list<string>
     */
    protected function besideActions(string $resource, string $page): array
    {
        try {
            $class = is_subclass_of($resource, Resource::class) ? FilamentActionRunner::pageClass($resource, $page) : null;
        } catch (Throwable) {
            return [];
        }

        return $class === null || is_subclass_of($class, ManageRelatedRecords::class)
            ? []
            : array_values(array_diff(array_keys($this->declaredOn($class)['declarations']->raw), [McpAction::class]));
    }

    /**
     * The entries `actions` or `relations` lists, per resource class.
     *
     * @return array<string, array<string, array<array-key, mixed>>>
     */
    protected function entries(string $setting): array
    {
        $read = [];

        foreach ($this->config->array("mcp-bridge.sources.filament.{$setting}", []) as $resource => $entries) {
            if (! is_string($resource) || $resource === '' || ! is_array($entries)) {
                continue;
            }

            foreach ($entries as $key => $value) {
                [$entry, $settings] = is_int($key) ? [$value, []] : [$key, $value];

                if (is_string($entry) && $entry !== '') {
                    $read[$resource][$entry] = is_array($settings) ? $settings : [];
                }
            }
        }

        return $read;
    }

    /**
     * The tables of related records that are lists, per resource class, each
     * as `<page>:<relationship>`: those `relations` names, and those whose
     * relation manager, or page that manages related records, opts itself in
     * with #[McpTool]. A manager on two pages is served on the first, the
     * view page, unless `relations` names the one meant.
     *
     * @return array<string, list<string>>
     */
    protected function configuredRelations(): array
    {
        $relations = array_map(array_keys(...), $this->entries('relations'));

        foreach (array_unique([...$this->panelResources(), ...array_keys($this->resourceEntries())]) as $resource) {
            $offered = $this->relationTables($resource);

            foreach (array_unique($offered) as $class) {
                $entries = array_keys($offered, $class, true);

                if ($this->declaredOn($class)['declarations']->optedIn() && array_intersect($entries, $relations[$resource] ?? []) === []) {
                    $relations[$resource][] = $entries[0];
                }
            }
        }

        return $this->notExcluded($relations);
    }

    /**
     * Those of a resource that is not excluded, which serves no tool,
     * whatever lists one. Left out before any is read, so that none of them
     * takes a name another resource's tool has.
     *
     * @template TEntries of array
     *
     * @param  array<string, TEntries>  $entries
     * @return array<string, TEntries>
     */
    protected function notExcluded(array $entries): array
    {
        return array_filter($entries, fn (string $resource): bool => ! $this->excluded($this->settings($resource)), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Each table of related records a resource's pages show, as the entry
     * that names it and the class that shows it: a relation manager on the
     * view page and on the edit page, then a page that manages them.
     *
     * @return array<string, class-string<RelationManager>|class-string<ManageRelatedRecords>>
     */
    protected function relationTables(string $resource): array
    {
        if (! is_subclass_of($resource, Resource::class)) {
            return [];
        }

        $tables = [];

        try {
            $pages = array_keys($resource::getPages());

            foreach (FilamentActionRunner::relationManagers($resource) as $relationship => $manager) {
                foreach (array_intersect(['view', 'edit'], $pages) as $page) {
                    $tables["{$page}:{$relationship}"] = FilamentActionRunner::managerClass($manager);
                }
            }

            foreach ($pages as $page) {
                $class = FilamentActionRunner::pageClass($resource, (string) $page);

                if ($class !== null && is_subclass_of($class, ManageRelatedRecords::class)) {
                    $tables["{$page}:table"] = $class;
                }
            }
        } catch (Throwable) {
            // A resource whose pages cannot be listed is refused by its own tools.
        }

        return $tables;
    }

    /**
     * One table's settings: the attributes of the class that shows it, with
     * its `relations` entry over them.
     *
     * @return array<array-key, mixed>
     */
    protected function relationSettings(string $resource, string $entry): array
    {
        $class = $this->relationTables($resource)[$entry] ?? null;

        return $this->merged($class === null ? [] : $this->declaredOn($class)['settings'], $this->entries('relations')[$resource][$entry] ?? []);
    }

    /**
     * The tables of related records each serving lists, and whether somebody
     * named one: those configured, and under `expose = all` every one a page
     * shows. A relationship whose related resource is switched off is not
     * found, nor one the resource withholds.
     *
     * @param  array<string, array{resource: string, panel: Panel|null, listed: bool, reads: bool}>  $servings
     * @param  list<string>  $excluded
     * @return array<string, array<string, bool>>
     */
    protected function relationEntriesServed(array $servings, array $excluded): array
    {
        $configured = $this->configuredRelations();
        $served = [];

        foreach ($servings as $key => $serving) {
            $resource = $serving['resource'];
            $served[$key] = array_fill_keys($configured[$resource] ?? [], true);

            if (! $serving['reads'] || ! $this->exposesAll($serving['panel']) || in_array($resource, $excluded, true)) {
                continue;
            }

            foreach ($this->relationTables($resource) as $entry => $class) {
                [$page, $relation] = explode(':', $entry, 2);

                if (! in_array(FilamentActionRunner::relatedResource($resource, $page, $relation, $serving['panel']), $excluded, true)
                    && $this->kept($this->settings($resource))($class::getRelationshipName())) {
                    $served[$key][$entry] ??= false;
                }
            }
        }

        return $served;
    }

    /**
     * An entry over the attributes, as a route's entry goes over its
     * attributes: it adds to what the code asks and never takes any of it
     * away. Either one excludes, and either one asks for a confirmation; the
     * lists add up; a single value is the entry's when it gives one.
     *
     * @param  array<array-key, mixed>  $declared
     * @param  array<array-key, mixed>  $entry
     * @return array<array-key, mixed>
     */
    protected function merged(array $declared, array $entry): array
    {
        $merged = [...$declared, ...$entry];

        foreach (['scopes', 'abilities', 'withhold', 'withhold_input', 'preview'] as $list) {
            $names = array_values(array_unique([...$this->strings($declared[$list] ?? null), ...$this->strings($entry[$list] ?? null)]));

            if ($names !== []) {
                $merged[$list] = $names;
            }
        }

        foreach (['exclude', 'confirm'] as $flag) {
            if (($declared[$flag] ?? null) === true) {
                $merged[$flag] = true;
            }
        }

        return $merged;
    }

    /**
     * What a class declares, in the keys of its entries: on a resource,
     * what its `resources` entry says, and in #[McpAction], what an
     * `actions` entry says. Read through the reader every source shares, so
     * a parent or trait passes on only what it withholds.
     *
     * @return array{declarations: Declarations, settings: array<array-key, mixed>, actions: array<string, array<array-key, mixed>>}
     */
    protected function declaredOn(string $resource): array
    {
        if (isset($this->resourceAttributes[$resource])) {
            return $this->resourceAttributes[$resource];
        }

        $declarations = class_exists($resource) ? $this->attributes->read($resource) : Declarations::none();

        $settings = array_filter([
            'exclude' => $declarations->ignored ?: null,
            'scopes' => $declarations->scopes,
            'abilities' => $declarations->abilities,
            'withhold' => $declarations->outputWithhold,
            'withhold_input' => array_values(array_unique(array_map(
                fn (McpParam $param): string => $param->name,
                array_filter($declarations->params, fn (McpParam $param): bool => $param->withhold),
            ))),
            'confirm' => $declarations->confirm === null ? null : true,
            'rate_limit' => $declarations->rateLimit?->toLimit(),
        ], fn (mixed $value): bool => $value !== null && $value !== []);

        $actions = [];

        // From the class alone: whether a tool exists is never inherited.
        foreach (class_exists($resource) ? $this->many(new ReflectionClass($resource), McpAction::class) : [] as $action) {
            $declared = array_filter([
                'exclude' => $action->exclude ?: null,
                'scopes' => $action->scopes,
                'abilities' => $action->abilities,
                'confirm' => $action->confirm,
                'withhold_input' => $action->withholdInput,
                'rate_limit' => $action->rateLimit,
                'preview' => $action->preview,
                'name' => $action->name,
                'read_form' => $action->readForm,
            ], fn (mixed $value): bool => $value !== null && $value !== []);

            foreach ((array) $action->entry as $entry) {
                $actions[$entry] = $this->merged($actions[$entry] ?? [], $declared);
            }
        }

        return $this->resourceAttributes[$resource] = ['declarations' => $declarations, 'settings' => $settings, 'actions' => $actions];
    }

    /** @param array<array-key, mixed> $settings */
    protected function actionCandidate(string $serving, string $resource, ?Panel $panel, string $entry, array $settings, bool $listed = true): ToolCandidate
    {
        // The panel a resource is read through is the panel its actions run
        // in, so the two cannot drift apart.
        $problems = $this->problems($resource, $panel, $this->settings($resource));
        $limit = $this->panelRateLimit($panel, 'write');

        if ($limit === false) {
            $problems[] = "is served through the [{$panel?->getId()}] panel, whose rate_limit is neither a rate nor a rate for read and for write";
        }

        $excluded = $this->excluded($settings);
        $segments = explode(':', $entry);
        [$page, $relation, $action] = count($segments) === 3 ? $segments : [$segments[0], null, $segments[1] ?? ''];
        $read = ['fields' => [], 'destructive' => true, 'consequence' => null, 'label' => null, 'description' => null, 'record' => true, 'related' => null, 'options' => []];
        $model = null;
        $key = null;
        $secrets = [];
        $unfillable = [];
        $unreadable = false;
        // What the attributes alone withhold, which the call is given in
        // its target, since it reads no attributes.
        $declaredInput = $this->strings($this->declaredActions($resource)['settings'][$entry]['withhold_input'] ?? null);
        // The relationship of a page that manages related records.
        $managed = null;
        $table = [];

        if ($page === '' || $action === '' || $relation === '' || count($segments) > 3) {
            $problems[] = "lists [{$entry}], which is not <page>:<action> or <page>:<relationship>:<action>, such as edit:close, table:close, edit:replies:create or, on a page that manages related records, replies:table:create";
        }

        if ($problems === [] && ! $excluded) {
            // A create asks the policy what the create page asks it.
            $ability = $page === 'create' || ($page === 'index' && $action === 'create') ? 'create' : 'viewAny';
            [$settings, $problems] = $this->defaultAuthority($resource, $settings, 'write', $ability, "filament:{$serving}:{$entry}", $panel);
        }

        if ($problems === [] && is_subclass_of($resource, Resource::class)) {
            try {
                $model = new ($resource::getModel());
                $key = FilamentExecutor::keyName($resource);
                $class = FilamentActionRunner::pageClass($resource, $page);
                $managed = $class !== null && is_subclass_of($class, ManageRelatedRecords::class) ? $class::getRelationshipName() : null;
                // Fields an agent never fills: this action's, the resource's,
                // and on a relationship's form the related resource's.
                $withheld = $this->strings($settings['withhold_input'] ?? null);

                foreach (array_filter([$resource, FilamentActionRunner::relatedResource($resource, $page, $relation, $panel)]) as $owner) {
                    $withheld = [...$withheld, ...$this->strings($this->settings($owner)['withhold_input'] ?? null)];
                    $declaredInput = [...$declaredInput, ...$this->strings($this->declaredOn($owner)['settings']['withhold_input'] ?? null)];
                }

                $relatedTo = $managed ?? $relation;
                $relatedModel = $relatedTo === null ? null : $this->relationship($model, $relatedTo)?->getRelated();
                $read = $this->actions->takingFiles($this->executor->setting($panel, 'files') === true)->read($resource, $page, $action, $relation, $withheld, $relatedTo === null ? null : fn (array $columns): bool => $this->searchable(
                    $columns,
                    ['withhold' => $this->withheldRelated($resource, $page, $relation ?? 'table', $relatedTo, $panel)],
                    $relatedModel ?? $model,
                ) && ($relatedModel === null || $this->shows($relatedModel, array_values(array_diff($columns, ['*'])))));
                $problems = $read['problems'];
                $unfillable = $read['unfillable'];
                $unreadable = $read['unreadable'];

                if ($unfillable !== []) {
                    $problems[] = 'its form requires '.implode(', ', array_map(fn (string $path): string => "[{$path}]", $unfillable)).', which withhold_input keeps an agent from filling, and with no record to fill it from the form could never be submitted';
                }

                // What an agent fills in passes through the company that runs
                // it, so a password, or a field named as a secret, keeps the
                // action from being served unless its entry accepts the field.
                $secrets = array_diff_key($read['secrets'], array_flip($this->strings($settings['accept_secrets'] ?? null)));

                if ($secrets !== []) {
                    $problems[] = 'its form asks for a secret, which an agent would hand to the company that runs it ('.$this->listed($secrets).'): name the field in the entry\'s accept_secrets to serve the action anyway';
                }

                // What a confirmation may name: what the resource shows of
                // the record the tool acts on, or what the action asks for.
                // A relation manager's action acts on a related record, not
                // the one the resource shows.
                $shown = [...($read['record'] && $relation === null ? $this->fields->read($resource, 'get')['fields'] : []), ...array_map(
                    fn (array $field): string => explode('.', $field['path'], 2)[0],
                    array_filter($read['fields'], fn (array $field): bool => ! $field['hidden']),
                )];

                if ($problems === [] && ($unknown = $this->unknownPreview($settings, $shown, $resource)) !== null) {
                    $problems[] = $unknown;
                }

                if ($problems === [] && ($page === 'table' || $read['related'] !== null)) {
                    $table = $this->rowInputs($resource, $page, $relation, $relatedTo, $model, $read['fields'], $panel);
                }
            } catch (Throwable $exception) {
                $problems[] = 'cannot be read without a request: '.$exception->getMessage();
                $unreadable = true;
            }
        }

        $label = $model === null ? 'record' : Str::lower(Str::headline(class_basename($model)));
        $where = $this->panelWords($panel);
        $shown = $read['label'] ?? Str::headline($action);
        $relationship = $managed ?? $relation;
        $related = $relationship === null ? null : Str::lower(Str::headline($relationship));
        $does = match (true) {
            $managed !== null && $relation === null => "Run the \"{$shown}\" action on one {$label}'s {$related}, as the header of its {$page} page in {$where} offers it.",
            $relation !== null => "Run the \"{$shown}\" action on one {$label}'s {$related}, as the {$related} table on its {$page} page in {$where} offers it.",
            $page === 'create' => "Create one {$label} with the form of its create page in {$where}.",
            $page === 'edit' && $action === 'save' => "Change one {$label} with the form of its edit page in {$where}.",
            $page === 'index' => "Run the \"{$shown}\" action from the {$label} list page in {$where}.",
            default => "Run the \"{$shown}\" action on one {$label}, as ".($page === 'table' ? "the {$label} table" : "the {$page} page")." in {$where} offers it.",
        };
        $description = $does.($page === 'edit' && $relation === null && $action === 'save' ? ' Send only the fields to change; the rest keep their values.' : '').($read['description'] === null ? '' : ' '.preg_replace('/[^.!?؟]$/u', '$0.', $read['description']))
            .($table === [] ? '' : ' Where the table does not show the '.($relation === null ? 'record' : 'row').' by default, send the '.implode(' or ', array_map(fn (string $input): string => Str::singular($input), array_keys($table))).' that does.');

        /** @var class-string $resource a missing class is refused by validate(), and the target is only ever read back */
        return new ToolCandidate(
            source: $this->key(),
            id: "filament:{$serving}:{$entry}",
            target: new FilamentActionTarget(
                $resource,
                $panel?->getId() ?? '',
                $page,
                $action,
                $this->strings($settings['preview'] ?? null),
                $relation,
                array_values(array_unique([
                    ...$this->strings($this->declaredOn($resource)['settings']['withhold'] ?? null),
                    // On a related record, what its list is kept from showing.
                    ...($relationship === null ? [] : $this->withheldRelated($resource, $page, $relation ?? 'table', $relationship, $panel)),
                ])),
                array_values(array_unique($declaredInput)),
            ),
            suggestedName: match (true) {
                $model === null => null,
                $relationship !== null => $this->namer->sanitised($this->namer->forAction($this->nouns[$serving] ?? $model::class, $action).'_'.Str::snake($relationship)),
                default => $this->namer->forAction($this->nouns[$serving] ?? $model::class, $action),
            },
            description: $description,
            groups: array_values(array_unique([...$this->declaredOn($resource)['declarations']->groups, ...$this->panelGroups($panel)])),
            // Destructive unless the action was read and shown not to be.
            safety: $read['destructive'] ? Safety::destructive() : new Safety(readOnly: false, destructive: false, idempotent: false, openWorld: false),
            meta: [
                'opted_in' => true,
                'ignored' => false,
                // Named in configuration or by an attribute, so a refusal is one somebody
                // did not mean; found by `expose = all`, the panel being a panel.
                'listed' => $listed,
                'class' => $resource,
                'operation' => 'action',
                // Beside the suggested name, which still decides which of the
                // actions that share it are served: giving one another name
                // brings in no other page's. Taken as written, but for the
                // panels after the first a resource is on, whose word it needs,
                // or whose id where the panel's own tools carry no word.
                'name' => match (true) {
                    ! is_string($settings['name'] ?? null) || $settings['name'] === '' => null,
                    $serving === $resource => $settings['name'],
                    default => ($this->word($panel) ?: $panel?->getId()).'_'.$settings['name'],
                },
                'page' => $page,
                'action' => $action,
                'panel' => $panel?->getId(),
                'key' => $key,
                'key_type' => $model !== null && $key === $model->getKeyName() ? $model->getKeyType() : 'string',
                'label' => $label,
                'fields' => $read['fields'],
                'options' => $read['options'],
                // Only a tool with a form an agent fills. One that has a field
                // of this name keeps it, since it was served before this was.
                'read_form' => ($settings['read_form'] ?? $this->executor->setting($panel, 'read_forms')) === true
                    && array_filter($read['fields'], fn (array $field): bool => ! $field['hidden']) !== []
                    && array_filter($read['fields'], fn (array $field): bool => explode('.', $field['path'], 2)[0] === ToolCall::READ_FORM) === [],
                'record' => $read['record'],
                'related' => $read['related'],
                'relation' => $related,
                'table' => $table,
                'excluded' => $excluded,
                'secrets' => array_keys($secrets),
                'unfillable' => $unfillable,
                'unreadable' => $unreadable,
                'problems' => $problems,
                'beside' => $this->besideActions($resource, $page),
            ],
            // Any value that is not empty asks, so a typo never runs unasked.
            declared: $this->declared($settings, confirmMessage: $this->asking($does), fallback: is_string($limit) ? $limit : null, asks: (bool) $this->executor->setting($panel, 'confirm_changes')),
            consequence: $read['consequence'],
        );
    }

    /**
     * What one entry says of its tool, beside the fields it shows, and the
     * message an #[McpConfirm] on its resource asks with. `$asks` is what
     * the source or the panel says of every tool of this kind, which an
     * entry or an attribute that says either way beats.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  list<string>  $outputFields
     */
    protected function declared(array $settings, array $outputFields = [], ?string $confirmMessage = null, ?string $fallback = null, bool $asks = false): Declared
    {
        // The tool's own limit, else its panel's; the source's is the compiler's to apply.
        $rateLimit = is_string($settings['rate_limit'] ?? null) && $settings['rate_limit'] !== '' ? $settings['rate_limit'] : $fallback;

        return new Declared(
            scopes: $this->strings($settings['scopes'] ?? null),
            abilities: $this->strings($settings['abilities'] ?? null),
            confirm: is_bool($settings['confirm'] ?? null) ? $settings['confirm'] : ($asks ?: null),
            confirmMessage: $confirmMessage,
            rateLimit: is_string($rateLimit) && $rateLimit !== '' ? $rateLimit : null,
            outputFields: $outputFields,
            // A field it names is never read; what it names inside the value
            // of one is taken out of the answer, by its path there. The key
            // is the one field it can name that is shown all the same.
            outputWithhold: array_values(array_map(fn (string $name): string => Str::start($name, 'data.'), array_diff($this->strings($settings['withhold'] ?? null), $outputFields))),
        );
    }

    /**
     * What a confirmation says will happen, for the person who reads it. What
     * the target is, said otherwise, names classes.
     */
    protected function asking(string $does): string
    {
        return 'This will '.lcfirst($does);
    }

    /**
     * Why an entry's `preview` cannot be honoured, or null when it can. A
     * field the resource does not show, or withholds, would put in front of
     * the person agreeing something the panel never shows them.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  list<string>  $shown
     */
    protected function unknownPreview(array $settings, array $shown, string $resource): ?string
    {
        $withheld = $this->strings($this->settings($resource)['withhold'] ?? null);
        $unknown = array_values(array_diff($this->strings($settings['preview'] ?? null), array_filter($shown, fn (string $field): bool => ! self::isUnder($withheld, $field))));

        return $unknown === []
            ? null
            : 'its preview names ['.implode(', ', $unknown).'], which is not a field this resource shows of a record or a field its form asks for, or is withheld';
    }

    /** @param array<array-key, mixed> $settings */
    protected function candidate(string $serving, string $resource, ?Panel $panel, array $settings, string $operation, bool $listed = true): ToolCandidate
    {
        $problems = $this->problems($resource, $panel, $settings);
        $limit = $this->panelRateLimit($panel, 'read');

        if ($limit === false) {
            $problems[] = "is served through the [{$panel?->getId()}] panel, whose rate_limit is neither a rate nor a rate for read and for write";
        }

        if ($problems === []) {
            [$settings, $problems] = $this->defaultAuthority($resource, $settings, 'read', 'viewAny', "filament:{$serving}:{$operation}", $panel);
        }
        $read = ['fields' => [], 'omitted' => [], 'toggled' => []];
        $table = [];
        $model = null;
        $key = null;

        if ($problems === [] && is_subclass_of($resource, Resource::class)) {
            // One resource that cannot be read costs its own tools, visibly,
            // and not the build.
            try {
                $model = new ($resource::getModel());
                $key = FilamentExecutor::keyName($resource);
                $read = $this->fields->read($resource, $operation);

                if ($operation === 'list') {
                    [$table, $omitted] = $this->tableInputs(fn (): array => $this->actions->table($resource), [
                        ...$settings,
                        'withhold' => $this->everyName($this->strings($settings['withhold'] ?? null), $model),
                    ], $model, $panel);
                    $read['omitted'] = [...$read['omitted'], ...$omitted];
                    $kept = $this->kept($settings);
                    // The key too, which an agent naming its fields is apt
                    // to name, and which every row carries either way.
                    $table['fields'] = array_values(array_unique([$key, ...array_filter($read['fields'], $kept)]));
                    $table['toggled'] = array_values(array_filter($read['toggled'], $kept));
                }

                // A list, and a get on a resource that shows records nowhere
                // but its table, answer through the list page's table query,
                // so without that page there is nothing to answer through.
                $pages = $resource::getPages();

                if (($operation === 'list' || (! isset($pages['view']) && ! isset($pages['edit']))) && FilamentActionRunner::pageClass($resource, 'table') === null) {
                    $problems[] = 'has no list page, whose table decides which records the panel shows';
                }

                // A list acts on no one record, so it has nothing to name.
                if (($unknown = $this->unknownPreview($settings, $operation === 'get' ? $read['fields'] : [], $resource)) !== null) {
                    $problems[] = $unknown;
                }
            } catch (Throwable $exception) {
                $problems[] = 'cannot be read without a request: '.$exception->getMessage();
            }

            if ($problems === [] && $read['fields'] === []) {
                $problems[] = $read['omitted'] === []
                    ? 'shows no field an agent could be given'
                    : 'shows no field that can be read without a request (left out: '.$this->listed($read['omitted']).')';
            }
        }

        $label = $model === null ? 'record' : Str::lower(Str::headline(class_basename($model)));
        $description = $this->describe($resource, $label, $operation, $panel, $key);

        /** @var class-string $resource a missing class is refused by validate(), and the target is only ever read back */
        return new ToolCandidate(
            source: $this->key(),
            id: "filament:{$serving}:{$operation}",
            target: new FilamentTarget(
                $resource,
                $panel?->getId() ?? '',
                $operation,
                $operation === 'get' ? $this->strings($settings['preview'] ?? null) : [],
                $this->strings($this->declaredOn($resource)['settings']['withhold'] ?? null),
            ),
            suggestedName: $model === null ? null : $this->namer->forModel($this->nouns[$serving] ?? $model::class, $operation),
            description: $description,
            groups: array_values(array_unique([...$this->declaredOn($resource)['declarations']->groups, ...$this->panelGroups($panel)])),
            safety: Safety::readOnly(),
            // For the lint, which warns of an attribute this source does not read.
            declarations: $this->declaredOn($resource)['declarations']->raw,
            meta: [
                'opted_in' => true,
                'ignored' => false,
                // Named in configuration or by an attribute, so a refusal is one somebody
                // did not mean; found by `expose = all`, the panel being a panel.
                'listed' => $listed,
                'class' => $resource,
                'operation' => $operation,
                'panel' => $panel?->getId(),
                'key' => $key,
                'key_type' => $model !== null && $key === $model->getKeyName() ? $model->getKeyType() : 'string',
                'label' => $label,
                'omitted' => $read['omitted'],
                'table' => $table,
                'problems' => $problems,
            ],
            // The key first, so every row of a list carries what `get` takes.
            // A withheld field is never read, so it cannot reach an answer by
            // any later path.
            declared: $this->declared($settings, $key === null ? [] : array_values(array_unique([$key, ...array_filter($read['fields'], $this->kept($settings))])), $this->declaredOn($resource)['declarations']->confirm->message ?? $this->asking($description), is_string($limit) ? $limit : null),
        );
    }

    /**
     * The list of one record's related records, as the relation manager on
     * its page, or the page that manages them, shows them. Its authority is
     * its own entry's, as an action's is: who may read orders has not been
     * given leave to read what is written about them.
     *
     * @param  array<string, true>  $rowKeys  the relationships whose row key an action served takes, as their words
     */
    protected function relationCandidate(string $serving, string $resource, ?Panel $panel, string $entry, bool $listed, array $rowKeys = []): ToolCandidate
    {
        $id = "filament:{$serving}:list:{$entry}";
        $settings = $this->relationSettings($resource, $entry);
        $excluded = $this->excluded($settings);
        $problems = $this->problems($resource, $panel, $this->settings($resource));
        $limit = $this->panelRateLimit($panel, 'read');
        [$page, $relation] = [...explode(':', $entry), '', ''];
        $class = $this->relationTables($resource)[$entry] ?? null;
        $declarations = $class === null ? Declarations::none() : $this->declaredOn($class)['declarations'];
        $read = ['fields' => [], 'omitted' => [], 'toggled' => []];
        $table = [];
        // Known of an excluded table too, which has to hold the name it takes
        // for the same records on another page not to be handed it.
        $owner = is_subclass_of($resource, Resource::class) ? $resource::getModel() : null;
        $relationship = $class === null ? null : $class::getRelationshipName();
        $model = null;
        $key = null;
        // What each row carries whether or not the table shows it: its key,
        // and where a record can be attached twice, the key of its link.
        $keys = [];
        $acts = '';

        if ($limit === false) {
            $problems[] = "is served through the [{$panel?->getId()}] panel, whose rate_limit is neither a rate nor a rate for read and for write";
        }

        if ($page === '' || $relation === '' || substr_count($entry, ':') !== 1) {
            $problems[] = "lists [{$entry}], which is not <page>:<relationship>, such as view:replies, or <page>:table for a page that manages related records";
        }

        if ($problems === [] && ! $excluded && is_subclass_of($resource, Resource::class)) {
            try {
                $model = new ($resource::getModel());
                $key = FilamentExecutor::keyName($resource);
                $livewire = $this->actions->relatedTable($resource, $page, $relation);
                $relates = is_string($livewire) ? null : $livewire->getRelationship();

                if (is_string($livewire)) {
                    $problems[] = $livewire;
                } elseif (! $relates instanceof Relation) {
                    $problems[] = "[{$relationship}] is not a relationship of the resource's model";
                } elseif (! $this->kept($this->settings($resource))($livewire::getRelationshipName())) {
                    $problems[] = "[{$relationship}] is a relationship the resource or security withholds";
                } else {
                    $related = $relates->getRelated();
                    [$settings, $problems] = $this->relationAuthority($resource, $livewire, $related, $settings, $id, $panel);
                    $settings['withhold'] = $this->withheldRelated($resource, $page, $relation, $livewire::getRelationshipName(), $panel);
                    $name = FilamentActionRunner::relatedKeyName($livewire::getRelationshipName(), $related);
                    $linked = $relates instanceof BelongsToMany && $livewire->getTable()->hasPivotRecordKeys();
                    $keys = [$related->getKeyName(), ...($linked ? [$name] : [])];
                    // Named only where something takes it: a related resource's
                    // own tools take the key by its own name.
                    $acts = match (true) {
                        ! isset($rowKeys[Str::lower(Str::headline($livewire::getRelationshipName()))]) => '',
                        $linked => " One can be here twice, so a tool that acts on one takes the {$name} of its row.",
                        default => " A tool that acts on one of them takes its {$related->getKeyName()} as {$name}.",
                    };
                    $read = $this->fields->readTable($livewire->getTable());
                    [$table, $omitted] = $this->tableInputs(fn (): array => $this->actions->readTable($livewire), $settings, $related, $panel);
                    $read['omitted'] = [...$read['omitted'], ...$omitted];
                    $kept = $this->kept($settings);
                    $table['fields'] = array_values(array_unique([$related->getKeyName(), ...array_filter($read['fields'], $kept)]));
                    $table['toggled'] = array_values(array_filter($read['toggled'], $kept));

                    if (($unknown = $this->unknownPreview($settings, [], $resource)) !== null) {
                        $problems[] = $unknown;
                    }

                    if ($problems === [] && $read['fields'] === []) {
                        $problems[] = 'shows no field that can be read without a request'.($read['omitted'] === [] ? '' : ' (left out: '.$this->listed($read['omitted']).')');
                    }
                }
            } catch (Throwable $exception) {
                $problems[] = 'cannot be read without a request: '.$exception->getMessage();
            }
        }

        $label = $owner === null ? 'record' : Str::lower(Str::headline(class_basename($owner)));
        $shown = Str::lower(Str::headline($relationship ?? $relation));
        $does = "List one {$label}'s {$shown}, as the {$shown} table on its {$page} page in {$this->panelWords($panel)} shows them, a page at a time.";

        /** @var class-string $resource a missing class is refused by validate(), and the target is only ever read back */
        return new ToolCandidate(
            source: $this->key(),
            id: $id,
            target: new FilamentRelationTarget($resource, $panel?->getId() ?? '', $page, $relation),
            // Never the name of the related resource's own list, which
            // `list_order_notes` would be beside an OrderNote resource's.
            suggestedName: $owner === null || $relationship === null ? null : $this->namer->sanitised(
                $this->namer->forAction($this->nouns[$serving] ?? $owner, 'list').'_related_'.Str::snake($relationship),
            ),
            description: $does.$acts,
            groups: array_values(array_unique([...$this->declaredOn($resource)['declarations']->groups, ...$declarations->groups, ...$this->panelGroups($panel)])),
            safety: Safety::readOnly(),
            declarations: $declarations->raw,
            meta: [
                'opted_in' => true,
                'ignored' => false,
                // Named by an entry or by an attribute, or found by `expose = all`.
                'listed' => $listed,
                'class' => $resource,
                'operation' => 'relation',
                'page' => $page,
                'panel' => $panel?->getId(),
                'key' => $key,
                'key_type' => $model !== null && $key === $model->getKeyName() ? $model->getKeyType() : 'string',
                'label' => $label,
                'relation' => $shown,
                'excluded' => $excluded,
                'omitted' => $read['omitted'],
                'table' => $table,
                'problems' => $problems,
            ],
            declared: $this->declared($settings, array_values(array_unique([...$keys, ...array_filter($read['fields'], $this->kept($settings))])), $declarations->confirm->message ?? $this->asking($does), is_string($limit) ? $limit : null),
        );
    }

    /**
     * Under `expose = all`, the authority a list of related records takes
     * when its entry names none: the owner's, and the related records' own.
     * Both, because a policy that lets a person see orders says nothing of
     * the notes on one. With `authority = resource` the manager answers for
     * them on every call, so what is asked here is only that something
     * behind it does: Filament lets everyone in where nothing says otherwise.
     *
     * @param  class-string<resource>  $resource
     * @param  array<array-key, mixed>  $settings
     * @return array{0: array<array-key, mixed>, 1: list<string>}
     */
    protected function relationAuthority(string $resource, RelationManager|ManageRelatedRecords $livewire, Model $related, array $settings, string $id, ?Panel $panel): array
    {
        $own = $this->strings($settings['abilities'] ?? null) !== [];
        [$settings, $problems] = $this->defaultAuthority($resource, $settings, 'read', 'viewAny', $id, $panel);

        if ($own || ! $this->exposesAll($panel)) {
            return [$settings, $problems];
        }

        $model = $related::class;
        $policy = $this->policies->silentOn($model, 'viewAny', $id) === null;

        if (! $this->fromResource($panel)) {
            if ($policy) {
                $settings['abilities'] = array_values(array_unique([...$this->strings($settings['abilities'] ?? null), "viewAny,{$model}"]));
            } else {
                $problems[] = "takes its ability from the [viewAny] method of [{$model}]'s policy too, which has none: write the policy method, or give the entry its own abilities";
            }

            return [$settings, $problems];
        }

        [$method, $base] = $livewire instanceof RelationManager ? ['canViewForRecord', RelationManager::class] : ['canAccess', ManageRelatedRecords::class];
        $relatedResource = $livewire::getRelatedResource();
        // A relation manager that skips authorization lets everyone in before
        // it asks its related resource; a page asks that resource first.
        $skips = $livewire::shouldSkipAuthorization() && ($livewire instanceof RelationManager || $relatedResource === null);
        $answered = (new ReflectionMethod($livewire, $method))->getDeclaringClass()->getName() !== $base
            || (! $skips && ($relatedResource === null
                ? $policy
                : is_subclass_of($relatedResource, Resource::class) && $this->unanswered($relatedResource, 'viewAny', $id) === null));

        if (! $answered) {
            $problems[] = 'takes its authority from ['.$livewire::class."], which has no answer of its own for these records: it does not override {$method}(), and nothing it asks answers for [viewAny], so Filament lets in everyone who may open the page: write one of them, or give the entry its own abilities";
        }

        return [$settings, $problems];
    }

    /**
     * The table's search, sorts, tabs and filters as a list takes them. A
     * sort on a field kept from agents, or a search across one, would answer
     * what its value is a row at a time, so neither is offered on one, be it
     * withheld, redacted or hidden by the model whose rows these are.
     *
     * @param  Closure(): array{search: list<string>, sorts: list<string>, tabs: list<string>, filters: list<FieldArray>, attributes: array<string, list<string>>, compares: array<string, list<string>>, models: array<string, class-string<Model>>, omitted: array<string, string>}  $table
     * @param  array<array-key, mixed>  $settings
     * @return array{0: array{search: bool, sorts: list<string>, tabs: list<string>, filters: list<FieldArray>}, 1: array<string, string>}
     */
    protected function tableInputs(Closure $table, array $settings, Model $model, ?Panel $panel): array
    {
        try {
            $read = $table();
        } catch (Throwable $exception) {
            return [['search' => false, 'sorts' => [], 'tabs' => [], 'filters' => []], ['table' => 'cannot be read without a request: '.$exception->getMessage()]];
        }

        $kept = $this->kept($settings, $model);
        $omitted = $read['omitted'];
        $sorts = array_values(array_filter($read['sorts'], fn (string $column): bool => $this->shows($model, $read['compares']["sort.{$column}"] ?? [])
            && array_filter([$column, ...($read['attributes']["sort.{$column}"] ?? [])], fn (string $compared): bool => ! $kept($compared)) === []));

        foreach (array_diff($read['sorts'], $sorts) as $column) {
            $omitted["sort.{$column}"] = 'a sort on a withheld, redacted or hidden field';
        }

        $search = $read['search'] !== [] && $this->searchable($read['search'], $settings, $model) && $this->shows($model, $read['compares']['search'] ?? []);

        if ($read['search'] !== [] && ! $search) {
            $omitted['search'] = 'the table searches a withheld, redacted or hidden field';
        }

        // A select or ternary filter on a kept-back attribute is the same
        // oracle as a sort on it.
        $filters = [];

        foreach ($read['filters'] as $field) {
            $name = explode('.', $field['wire']['name'] ?? '', 2)[0];

            if ($this->shows($model, $read['compares']["filter.{$name}"] ?? [])
                && array_filter([$name, ...($read['attributes'][$name] ?? [])], fn (string $column): bool => ! $kept($column)) === []) {
                // A key no tool here lists is one the agent may never come across.
                if (isset($read['models'][$name]) && ! $this->lists($read['models'][$name], $panel)) {
                    $field['description'] = trim(($field['description'] ?? '').' No tool lists the records it takes, so their keys come only from what other tools return.');
                }

                $filters[] = $field;
            } else {
                $omitted["filter.{$name}"] = 'a filter on a withheld, redacted or hidden field';
            }
        }

        return [['search' => $search, 'sorts' => $sorts, 'tabs' => $read['tabs'], 'filters' => $filters], $omitted];
    }

    /**
     * The filters and tabs of the table a record action is on, as its list
     * takes them, for the row it acts on may be one that only they show. A
     * field of the action's own form keeps its name.
     *
     * @param  class-string<resource>  $resource
     * @param  list<FieldArray>  $form
     * @return array{filters?: list<FieldArray>, tabs?: list<string>}
     */
    protected function rowInputs(string $resource, string $page, ?string $relation, ?string $relationship, Model $model, array $form, ?Panel $panel): array
    {
        $livewire = $relationship === null ? null : $this->actions->relatedTable($resource, $page, $relation ?? 'table');

        if (is_string($livewire)) {
            return [];
        }

        $settings = $this->settings($resource);
        [$table] = $livewire === null
            ? $this->tableInputs(fn (): array => $this->actions->table($resource), [
                ...$settings,
                'withhold' => $this->everyName($this->strings($settings['withhold'] ?? null), $model),
            ], $model, $panel)
            : $this->tableInputs(fn (): array => $this->actions->readTable($livewire), [
                'withhold' => $this->withheldRelated($resource, $page, $relation ?? 'table', $relationship, $panel),
            ], $this->relationship($model, $relationship)?->getRelated() ?? $model, $panel);
        $taken = array_map(fn (array $field): string => explode('.', $field['path'], 2)[0], $form);

        return array_filter([
            'filters' => in_array('filter', $taken, true) ? [] : $table['filters'],
            'tabs' => in_array('tab', $taken, true) ? [] : $table['tabs'],
        ]);
    }

    /**
     * Whether a column may be named to an agent, as an input or as a field it
     * is sent: not one the resource withholds, nor one `security.withhold` or
     * `security.redact` names, nor, for the rows of a model, one its
     * `$hidden` names.
     *
     * @param  array<array-key, mixed>  $settings
     * @return Closure(string): bool
     */
    protected function kept(array $settings, ?Model $model = null): Closure
    {
        $withheld = $this->strings($settings['withhold'] ?? null);

        return function (string $column) use ($withheld, $model): bool {
            $column = self::dotted($column);

            return ! self::isUnder($withheld, $column)
                && ! $this->redactor->isFieldWithheld($column)
                // By its path in the answer too: `data.status` names the row's own
                // status, which a filter may call by its table.
                && ! $this->redactor->isFieldWithheld($model === null ? $column : Str::chopStart($column, $model->getTable().'.'), at: 'data')
                && ! $this->redactor->isSecret($column)
                && ($model === null || ! $this->hidden($model, $column, fn (Model $model, string $attribute): bool => in_array($attribute, $model->getHidden(), true)));
        };
    }

    /** A key inside a JSON column, which a query names `meta->note`, as a field of it is named. */
    protected static function dotted(string $column): string
    {
        return str_replace('->', '.', $column);
    }

    /**
     * Whether one of the names is a column's, or holds it as `customer` does
     * `customer.email`.
     *
     * @param  list<string>  $names
     */
    protected static function isUnder(array $names, string $column): bool
    {
        return array_filter($names, fn (string $name): bool => str_starts_with("{$column}.", "{$name}.")) !== [];
    }

    /**
     * Whether an answer would carry each column an input compares. Asked of
     * those alone: `$visible` names what a model gives out, so by it the name
     * of an input that is no attribute, such as `trashed`, would read as hidden.
     *
     * @param  list<string>  $compared
     */
    protected function shows(Model $model, array $compared): bool
    {
        return array_filter($compared, fn (string $column): bool => $this->hidden($model, $column, FilamentExecutor::hides(...))) === [];
    }

    /**
     * Whether a model on the way to the column hides it, as the answer finds when it reads the value.
     *
     * @param  Closure(Model, string): bool  $hides
     */
    protected function hidden(Model $model, string $column, Closure $hides): bool
    {
        $path = explode('.', self::dotted(Str::chopStart($column, $model->getTable().'.')));
        $attribute = array_pop($path);

        // Only what stands before a dot is called as a relationship: a filter
        // may be named `created` or `delete`, which are methods of any model.
        foreach ($path as $segment) {
            if ($hides($model, $segment)) {
                return true;
            }

            $relation = $this->relationship($model, $segment);

            if ($relation === null) {
                return false;
            }

            $model = $relation->getRelated();
        }

        return $hides($model, $attribute);
    }

    /**
     * Whether a search across the columns tells nothing kept from agents. A
     * `*` is a column only a closure knows, which nothing withheld can be
     * told apart from.
     *
     * @param  list<string>  $columns
     * @param  array<array-key, mixed>  $settings
     */
    protected function searchable(array $columns, array $settings, Model $model): bool
    {
        $kept = $this->kept($settings, $model);
        $withholds = $this->strings($settings['withhold'] ?? null) !== [] || $this->config->array('mcp-bridge.security.withhold', []) !== [];

        return array_filter($columns, fn (string $column): bool => ! $kept($column) || ($column === '*' && $withholds)) === [];
    }

    /**
     * What is kept from agents of the records a relationship shows, as names
     * on those records: what an entry of the relationship withholds, what
     * their resource does, and what the owner's resource withholds by a path
     * through the relationship, such as `notes.body`. An entry on any page
     * counts, because the list is usually the view page's and the attach
     * that searches the same records the edit page's.
     *
     * @return list<string>
     */
    protected function withheldRelated(string $resource, string $page, string $relation, string $relationship, ?Panel $panel): array
    {
        $related = FilamentActionRunner::relatedResource($resource, $page, $relation, $panel);
        $entries = array_keys(array_filter($this->relationTables($resource), fn (string $class): bool => $class::getRelationshipName() === $relationship));
        $through = array_filter($this->strings($this->settings($resource)['withhold'] ?? null), fn (string $field): bool => str_starts_with($field, "{$relationship}."));

        $withheld = array_values(array_unique([
            ...array_merge(...array_map(fn (string $entry): array => $this->strings($this->relationSettings($resource, $entry)['withhold'] ?? null), $entries)),
            ...($related === null ? [] : $this->strings($this->settings($related)['withhold'] ?? null)),
            ...array_map(fn (string $field): string => Str::after($field, "{$relationship}."), $through),
        ]));

        $relates = is_subclass_of($resource, Resource::class) ? $this->relationship(new ($resource::getModel()), $relationship) : null;

        if ($relates === null) {
            return $withheld;
        }

        $link = $relates instanceof BelongsToMany ? $relates : null;

        // What the link's own model hides too: Filament puts the columns of
        // the link on the related record, whose `$hidden` knows nothing of them.
        return $this->everyName([...$withheld, ...$this->strings($link?->newPivot()->getHidden())], $relates->getRelated(), $link);
    }

    /**
     * A model's relationship by name, or null when it has none or it cannot be built here.
     *
     * @return Relation<Model, Model, mixed>|null
     */
    protected function relationship(Model $model, string $name): ?Relation
    {
        try {
            $relates = $model->isRelation($name) ? $model->{$name}() : null;
        } catch (Throwable) {
            return null;
        }

        return $relates instanceof Relation ? $relates : null;
    }

    /**
     * Each withheld name in every form a table may say it. A filter or a sort
     * may name a column by its database table, and a column of the link of a
     * many-to-many relationship is `pivot.role`, `memberships.role` and, as
     * Filament selects it onto the related record, `role`.
     *
     * @param  list<string>  $withheld
     * @param  BelongsToMany<Model, Model>|null  $link
     * @return list<string>
     */
    protected function everyName(array $withheld, Model $model, ?BelongsToMany $link = null): array
    {
        $prefixes = [$model->getTable().'.', ...($link === null ? [] : [$link->getPivotAccessor().'.', $link->getTable().'.'])];
        $names = [];

        foreach ($withheld as $name) {
            $prefix = Arr::first($prefixes, fn (string $prefix): bool => str_starts_with($name, $prefix), '');
            $bare = substr($name, strlen($prefix));

            array_push($names, $name, $bare, ...array_map(fn (string $prefix): string => $prefix.$bare, $prefixes));
        }

        return array_values(array_unique($names));
    }

    /**
     * Whether a resource of the panel serves list and get for a model.
     *
     * @param  class-string<Model>  $model
     */
    protected function lists(string $model, ?Panel $panel): bool
    {
        $lister = $panel?->getModelResource($model);

        return $lister !== null && ! $this->excluded($this->settings($lister)) && (isset($this->configured()[$lister]) || $this->exposesAll($panel));
    }

    /**
     * Why the resource cannot be served through its panel, in words for
     * `mcp-bridge:lint --refused`. Asked before anything about the resource
     * is read, because each answer makes reading it pointless.
     *
     * @param  array<array-key, mixed>  $settings
     * @return list<string>
     */
    protected function problems(string $resource, ?Panel $panel, array $settings): array
    {
        if (! is_subclass_of($resource, Resource::class)) {
            return ['is not a Filament resource class'];
        }

        // An entry's own panel is the only one asked; otherwise every panel
        // `sources.filament.panel` names was.
        $own = array_values(array_filter(
            $this->strings(is_string($settings['panel'] ?? null) ? [$settings['panel']] : ($settings['panel'] ?? null)),
            fn (string $id): bool => $id !== '',
        ));
        $bracketed = fn (string ...$ids): string => implode(', ', array_map(fn (string $id): string => "[{$id}]", $ids));

        if ($panel === null) {
            // Of the panels an entry names, the ones nobody registered.
            $named = $own === []
                ? $this->executor->panelIds()
                : array_map(strval(...), array_keys(array_filter($this->executor->panelsFor($resource), fn (?Panel $panel): bool => $panel === null)));

            return [match (count($named)) {
                0 => 'has no panel to be read through: set sources.filament.panel, or make one panel the default',
                1 => "names the panel [{$named[0]}], which is not registered",
                default => "is read through the panels {$bracketed(...$named)}, none of which is registered",
            }];
        }

        if (! in_array($resource, $panel->getResources(), true)) {
            $asked = array_map(fn (Panel $panel): string => $panel->getId(), $this->executor->panels());

            return [$own !== [] || count($asked) < 2
                ? "is not registered on the [{$panel->getId()}] panel"
                : "is not registered on any of the {$bracketed(...$asked)} panels"];
        }

        // Filament scopes a tenant's records with a global scope that only
        // filters once a request has named the tenant. A tool call names
        // none, so served it would list every tenant's records, unless the
        // panel's entry says the application's own resolver names the
        // tenant, which the executor then sets for the call and refuses
        // without.
        if ($panel->hasTenancy()) {
            return match (true) {
                ! $this->executor->servesTenancy($panel) => ["belongs to the [{$panel->getId()}] panel, which scopes records to a tenant, and a tool call has no tenant to scope them to"],
                ! $this->executor->resolvesTenant() => ["belongs to the [{$panel->getId()}] panel, whose tenancy is switched on, and nothing is bound to ".ResolvesTenant::class.' to say which tenant a call belongs to'],
                // Its billing middleware is not run, and mirroring it here
                // would be a second place to decide who has paid.
                $panel->isTenantSubscriptionRequired() => ["belongs to the [{$panel->getId()}] panel, which requires a tenant subscription that a tool call cannot check"],
                default => [],
            };
        }

        return [];
    }

    /** The words a description uses for the panel: `sources.filament.panel_names`, else "the <id> panel". */
    protected function panelWords(?Panel $panel): string
    {
        return $panel === null ? 'its panel' : $this->config->string("mcp-bridge.sources.filament.panel_names.{$panel->getId()}", "the {$panel->getId()} panel");
    }

    /**
     * What a resource's record is called in a sentence.
     *
     * @param  class-string<resource>  $resource
     */
    protected function noun(string $resource): string
    {
        return Str::lower(Str::headline(class_basename($resource::getModel())));
    }

    protected function describe(string $resource, string $label, string $operation, ?Panel $panel, ?string $key): string
    {
        $where = $this->panelWords($panel);
        $parent = is_subclass_of($resource, Resource::class) ? Arr::last(FilamentActionRunner::parents($resource))['resource'] ?? null : null;
        $whose = $parent === null ? '' : "one {$this->noun($parent)}'s ";

        return $operation === 'list'
            ? "List {$whose}".Str::plural($label)." as {$where} shows them in its table, a page at a time."
            : "Read one {$label} by its ".($key ?? 'key').", with what {$where} shows on its page.";
    }

    /** @param array<string, string> $omitted */
    protected function listed(array $omitted): string
    {
        return implode(', ', array_map(
            fn (string $name, string $reason): string => "{$name}: {$reason}",
            array_keys($omitted),
            $omitted,
        ));
    }

    /** @return list<string> */
    protected function strings(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, 'is_string'))
            : [];
    }
}
