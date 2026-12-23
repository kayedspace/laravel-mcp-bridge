<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Sources;

use Closure;
use Filament\Infolists\Components\Entry;
use Filament\Infolists\Components\ImageEntry;
use Filament\Panel;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\Column;
use Filament\Tables\Columns\ColumnGroup;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\Layout\Component as ColumnLayout;
use Filament\Tables\Table;
use Illuminate\Config\Repository;
use Illuminate\Database\Eloquent\Model;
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
use KayedSpace\McpBridge\Discovery\ToolNamer;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Query\QueryDefinition;
use KayedSpace\McpBridge\Query\QuerySchema;
use KayedSpace\McpBridge\Schema\FormRequestReader;
use KayedSpace\McpBridge\Security\PolicyRequirement;
use KayedSpace\McpBridge\Support\ReadsAttributes;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;

/**
 * Filament resources as read tools: a list and a get per configured
 * resource, answering what the resource's table and infolist show to the
 * same person in the panel. Beside them, the resource's actions as change
 * tools, one per action listed, run through the page that offers it.
 *
 * A resource's exposure and authority are written one resource at a time,
 * in configuration or as attributes on the resource class, which is where
 * a modular application keeps them: each attribute is the form of one
 * setting, and the two combine as a route's attributes and its entry do.
 * What a resource also carries is its own query and its own policy checks,
 * and the tools go through both on every call.
 *
 * The fields are read here, once, from the table's columns and the
 * infolist's entries, and stored as names. Anything whose presence or value
 * Filament decides with a closure is left out rather than guessed: a closure
 * is asked about a person and a record, and neither exists at build time.
 *
 * @phpstan-import-type FieldArray from Field
 */
class FilamentSource implements PreviewsCalls, Source
{
    use ReadsAttributes;

    /** The aggregates a column asks Filament to add to the table's own query, which a tool call never runs. */
    protected const AGGREGATES = [
        'relationshipsToCount',
        'relationshipsToExistenceCheck',
        'relationshipToAvg',
        'relationshipToMax',
        'relationshipToMin',
        'relationshipToSum',
    ];

    /** @var array<string, string> what each resource's tools are named for, set per discovery */
    protected array $nouns = [];

    /** @var array<string, array{declarations: Declarations, settings: array<array-key, mixed>, actions: array<string, array<array-key, mixed>>}> each resource's attributes, read once */
    protected array $resourceAttributes = [];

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
                $entries[$key][$entry] ??= [[], false];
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
        }

        // Grouped by the name each would take, so one name is one tool.
        $named = [];

        foreach ($entries as $key => $list) {
            foreach ($list as $entry => [$settings, $listed]) {
                $candidate = $this->actionCandidate((string) $key, $servings[$key]['resource'], $servings[$key]['panel'], $entry, $settings, $listed);

                $named[$candidate->suggestedName ?? $candidate->id][] = $candidate;
            }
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
     * Every resource served, once per panel it is served through, and
     * whether somebody named it. The first panel a resource is served
     * through keeps the key it always had, the class, so its tools keep
     * their ids; each further panel adds its id after an `@`.
     *
     * `reads` is false for a class that only `actions` names, which gets no
     * list and no get.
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

        foreach (array_keys($this->configuredActions()) as $resource) {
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
     * page's header and last a page that manages related records. An
     * entry carrying `exclude` takes the name out rather
     * than handing it to the next page's action.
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
            is_string($page = $candidate->meta['page'] ?? null) ? $order[$page] ?? 5 : 5,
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
            $model = $resource::getModel();

            if ($this->fromResource($panel)) {
                $unanswered = $this->unanswered($resource, $ability, $id);

                if ($unanswered === null) {
                    $settings['abilities'] = [($ability === 'create' ? FilamentExecutor::CREATE : FilamentExecutor::ACCESS).",{$resource}"];
                } else {
                    $problems[] = $unanswered;
                }
            } elseif ($this->policies->silentOn($model, $ability, $id) === null) {
                $settings['abilities'] = ["{$ability},{$model}"];
            } else {
                $problems[] = "takes its ability from the [{$ability}] method of [{$model}]'s policy, which has none: write the policy method, or give the entry its own abilities";
            }
        }

        return [$settings, $problems];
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

        if ($operation === 'list') {
            $max = $this->config->integer('mcp-bridge.output.max_items', 25);

            // The same paging a model list offers, so `page` and `per_page`
            // mean one thing whichever source a list came from.
            $schema = $this->queries->forDefinition(
                new QueryDefinition(pagination: new Paginate(perPage: min(15, $max), max: $max)),
                $max,
            );

            return $schema->with(...$this->tableFields($candidate));
        }

        $key = $candidate->meta['key'] ?? null;

        if (! is_string($key) || $key === '') {
            return InputSchema::empty();
        }

        $label = is_string($candidate->meta['label'] ?? null) ? $candidate->meta['label'] : 'record';
        $relation = is_string($candidate->meta['relation'] ?? null) ? $candidate->meta['relation'] : null;
        $schema = InputSchema::empty();

        // A create, or an action from the list page, names no record.
        if (($candidate->meta['record'] ?? true) !== false) {
            $schema = $schema->with(new Field(
                path: $key,
                type: ($candidate->meta['key_type'] ?? null) === 'int' ? FieldType::Integer : FieldType::String,
                required: true,
                description: 'Which '.$label.match (true) {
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
     * The list's table inputs, named as a person reads the table: `search`,
     * `sort`, `tab` and `filter`. The table's own default applies to each
     * one left out, as it does on the page.
     *
     * @return list<Field>
     */
    protected function tableFields(ToolCandidate $candidate): array
    {
        $table = $candidate->meta['table'] ?? [];

        if (! is_array($table)) {
            return [];
        }

        $label = is_string($candidate->meta['label'] ?? null) ? $candidate->meta['label'] : 'record';
        $fields = [];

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
            $fields[] = new Field(path: 'tab', type: FieldType::String, description: "Which tab of the list page to read. Without one, the first: [{$tabs[0]}].", enum: $tabs, wire: new Wire(in: WireIn::Body, name: 'tab'), origin: ['filament:table']);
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
     * those a resource of the panel or of `resources` declares with
     * #[McpAction]. A resource's read authority is never an action's: a
     * token that may read tickets has not been given leave to close them.
     *
     * @return array<string, array<string, array<array-key, mixed>>>
     */
    protected function configuredActions(): array
    {
        $actions = [];

        foreach ($this->config->array('mcp-bridge.sources.filament.actions', []) as $resource => $entries) {
            if (! is_string($resource) || $resource === '' || ! is_array($entries)) {
                continue;
            }

            foreach ($entries as $key => $value) {
                [$entry, $settings] = is_int($key) ? [$value, []] : [$key, $value];

                if (is_string($entry) && $entry !== '') {
                    $actions[$resource][$entry] = is_array($settings) ? $settings : [];
                }
            }
        }

        $resources = [...$this->panelResources(), ...array_keys($this->resourceEntries()), ...array_keys($actions)];

        foreach (array_unique($resources) as $resource) {
            foreach ($this->declaredOn($resource)['actions'] as $entry => $settings) {
                $actions[$resource][$entry] = $this->merged($settings, $actions[$resource][$entry] ?? []);
            }
        }

        return $actions;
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
     * What a resource class declares, in the keys of its entries: on the
     * class, what its `resources` entry says, and in #[McpAction], what an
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
        $read = ['fields' => [], 'destructive' => true, 'label' => null, 'description' => null, 'record' => true, 'related' => null, 'options' => []];
        $model = null;
        $key = null;
        $secrets = [];
        $unfillable = [];
        // What the attributes alone withhold, which the call is given in
        // its target, since it reads no attributes.
        $declaredInput = $this->strings($this->declaredOn($resource)['actions'][$entry]['withhold_input'] ?? null);
        // The relationship of a page that manages related records.
        $managed = null;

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

                $read = $this->actions->read($resource, $page, $action, $relation, $withheld);
                $problems = $read['problems'];
                $unfillable = $read['unfillable'];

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
                $shown = [...($read['record'] && $relation === null ? $this->read($resource, 'get')['fields'] : []), ...array_map(
                    fn (array $field): string => explode('.', $field['path'], 2)[0],
                    array_filter($read['fields'], fn (array $field): bool => ! $field['hidden']),
                )];

                if ($problems === [] && ($unknown = $this->unknownPreview($settings, $shown, $resource)) !== null) {
                    $problems[] = $unknown;
                }
            } catch (Throwable $exception) {
                $problems[] = 'cannot be read without a request: '.$exception->getMessage();
            }
        }

        $label = $model === null ? 'record' : Str::lower(Str::headline(class_basename($model)));
        $where = $this->panelWords($panel);
        $shown = $read['label'] ?? Str::headline($action);
        $relationship = $managed ?? $relation;
        $related = $relationship === null ? null : Str::lower(Str::headline($relationship));
        $description = match (true) {
            $managed !== null && $relation === null => "Run the \"{$shown}\" action on one {$label}'s {$related}, as the header of its {$page} page in {$where} offers it.",
            $relation !== null => "Run the \"{$shown}\" action on one {$label}'s {$related}, as the {$related} table on its {$page} page in {$where} offers it.",
            $page === 'create' => "Create one {$label} with the form of its create page in {$where}.",
            $page === 'edit' && $action === 'save' => "Change one {$label} with the form of its edit page in {$where}. Send only the fields to change; the rest keep their values.",
            $page === 'index' => "Run the \"{$shown}\" action from the {$label} list page in {$where}.",
            default => "Run the \"{$shown}\" action on one {$label}, as ".($page === 'table' ? "the {$label} table" : "the {$page} page")." in {$where} offers it.",
        }.($read['description'] === null ? '' : ' '.rtrim($read['description'], '. ').'.');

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
                $this->strings($this->declaredOn($resource)['settings']['withhold'] ?? null),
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
                'page' => $page,
                'action' => $action,
                'panel' => $panel?->getId(),
                'key' => $key,
                'key_type' => $model !== null && $key === $model->getKeyName() ? $model->getKeyType() : 'string',
                'label' => $label,
                'fields' => $read['fields'],
                'options' => $read['options'],
                'record' => $read['record'],
                'related' => $read['related'],
                'relation' => $related,
                'excluded' => $excluded,
                'secrets' => array_keys($secrets),
                'unfillable' => $unfillable,
                'problems' => $problems,
            ],
            declared: $this->declared($settings, fallback: is_string($limit) ? $limit : null),
        );
    }

    /**
     * What one entry says of its tool, beside the fields it shows, and the
     * message an #[McpConfirm] on its resource asks with.
     *
     * @param  array<array-key, mixed>  $settings
     * @param  list<string>  $outputFields
     */
    protected function declared(array $settings, array $outputFields = [], ?string $confirmMessage = null, ?string $fallback = null): Declared
    {
        // The tool's own limit, else its panel's; the source's is the compiler's to apply.
        $rateLimit = is_string($settings['rate_limit'] ?? null) && $settings['rate_limit'] !== '' ? $settings['rate_limit'] : $fallback;

        return new Declared(
            scopes: $this->strings($settings['scopes'] ?? null),
            abilities: $this->strings($settings['abilities'] ?? null),
            confirm: is_bool($settings['confirm'] ?? null) ? $settings['confirm'] : null,
            confirmMessage: $confirmMessage,
            rateLimit: is_string($rateLimit) && $rateLimit !== '' ? $rateLimit : null,
            outputFields: $outputFields,
        );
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
        $unknown = array_values(array_diff($this->strings($settings['preview'] ?? null), array_diff($shown, $withheld)));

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
        $read = ['fields' => [], 'omitted' => []];
        $table = [];
        $model = null;
        $key = null;

        if ($problems === [] && is_subclass_of($resource, Resource::class)) {
            // One resource that cannot be read costs its own tools, visibly,
            // and not the build.
            try {
                $model = new ($resource::getModel());
                $key = FilamentExecutor::keyName($resource);
                $read = $this->read($resource, $operation);

                if ($operation === 'list') {
                    [$table, $omitted] = $this->tableInputs($resource, $settings, $panel);
                    $read['omitted'] = [...$read['omitted'], ...$omitted];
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
            description: $this->describe($label, $operation, $panel, $key),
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
            declared: $this->declared($settings, $key === null ? [] : array_values(array_diff(
                array_unique([$key, ...$read['fields']]),
                array_diff($this->strings($settings['withhold'] ?? null), [$key]),
            )), $this->declaredOn($resource)['declarations']->confirm?->message, is_string($limit) ? $limit : null),
        );
    }

    /**
     * The table's search, sorts, tabs and filters as a list takes them. A
     * sort on a field kept from agents, or a search across one, would answer
     * what its value is a row at a time, so neither is offered on one.
     *
     * @param  class-string<resource>  $resource
     * @param  array<array-key, mixed>  $settings
     * @return array{0: array{search: bool, sorts: list<string>, tabs: list<string>, filters: list<FieldArray>}, 1: array<string, string>}
     */
    protected function tableInputs(string $resource, array $settings, ?Panel $panel): array
    {
        try {
            $read = $this->actions->table($resource);
        } catch (Throwable $exception) {
            return [['search' => false, 'sorts' => [], 'tabs' => [], 'filters' => []], ['table' => 'cannot be read without a request: '.$exception->getMessage()]];
        }

        $withheld = $this->strings($settings['withhold'] ?? null);
        $kept = fn (string $column): bool => ! in_array($column, $withheld, true)
            && ! $this->redactor->isWithheld($column)
            && ! $this->redactor->isSecret($column);
        $omitted = $read['omitted'];
        $sorts = array_values(array_filter($read['sorts'], $kept));

        foreach (array_diff($read['sorts'], $sorts) as $column) {
            $omitted["sort.{$column}"] = 'a sort on a withheld or redacted field';
        }

        $search = $read['search'] !== [] && array_filter($read['search'], fn (string $column): bool => ! $kept($column) || ($column === '*' && ($withheld !== [] || $this->config->array('mcp-bridge.security.withhold', []) !== []))) === [];

        if ($read['search'] !== [] && ! $search) {
            $omitted['search'] = 'the table searches a withheld or redacted field';
        }

        // A select or ternary filter on a kept-back attribute is the same
        // oracle as a sort on it.
        $filters = [];

        foreach ($read['filters'] as $field) {
            $name = explode('.', $field['wire']['name'] ?? '', 2)[0];

            if (array_filter([$name, ...($read['attributes'][$name] ?? [])], fn (string $column): bool => ! $kept($column)) === []) {
                // A key no tool here lists is one the agent may never come across.
                if (isset($read['models'][$name]) && ! $this->lists($read['models'][$name], $panel)) {
                    $field['description'] = trim(($field['description'] ?? '').' No tool lists the records it takes, so their keys come only from what other tools return.');
                }

                $filters[] = $field;
            } else {
                $omitted["filter.{$name}"] = 'a filter on a withheld or redacted field';
            }
        }

        return [['search' => $search, 'sorts' => $sorts, 'tabs' => $read['tabs'], 'filters' => $filters], $omitted];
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
                $this->executor->setting($panel, 'tenancy') !== true => ["belongs to the [{$panel->getId()}] panel, which scopes records to a tenant, and a tool call has no tenant to scope them to"],
                ! $this->executor->resolvesTenant() => ["belongs to the [{$panel->getId()}] panel, whose tenancy is switched on, and nothing is bound to ".ResolvesTenant::class.' to say which tenant a call belongs to'],
                // Its billing middleware is not run, and mirroring it here
                // would be a second place to decide who has paid.
                $panel->isTenantSubscriptionRequired() => ["belongs to the [{$panel->getId()}] panel, which requires a tenant subscription that a tool call cannot check"],
                default => [],
            };
        }

        return [];
    }

    /**
     * The fields the operation shows: the table's columns for a list, the
     * infolist's entries for one record, and the columns again for a
     * resource with no infolist, which a person in the panel sees in the
     * table row anyway.
     *
     * @param  class-string<resource>  $resource
     * @return array{fields: list<string>, omitted: array<string, string>}
     */
    protected function read(string $resource, string $operation): array
    {
        $livewire = $this->livewire($resource);

        if ($operation === 'get') {
            $schema = Schema::make($livewire);
            $resource::infolist($schema);
            $components = $schema->getComponents(withHidden: true);

            if ($components !== []) {
                return $this->entries($components);
            }
        }

        $table = Table::make($livewire);
        $resource::configureTable($table);

        $read = ['fields' => [], 'omitted' => []];

        // The table flattens a split or a stack into its columns and keeps
        // the layout apart, so a layout's own visibility is read from there.
        $collapsible = $table->getCollapsibleColumnsLayout();
        $blocked = $this->blockedColumns([...$table->getColumnsLayout(), ...($collapsible === null ? [] : [$collapsible])]);

        foreach ($table->getColumns() as $name => $column) {
            $reason = $blocked[$name] ?? $this->unreadable($column);

            if ($reason === null) {
                $read['fields'][] = $name;
            } else {
                $read['omitted'][$name] = $reason;
            }
        }

        return $read;
    }

    /**
     * The resource's own index page, unmounted, because a table and a
     * schema both need a component to belong to and its closures are never
     * asked anything here. A resource without one gets the base list page.
     *
     * @param  class-string<resource>  $resource
     */
    protected function livewire(string $resource): ListRecords
    {
        $page = ($resource::getPages()['index'] ?? null)?->getPage();

        return is_string($page) && is_subclass_of($page, ListRecords::class) ? new $page : new ListRecords;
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
     * children are paths under it; a layout component's visibility applies
     * to everything inside it, and a layout component that reads another
     * record or another state path takes its entries with it, because their
     * names are no longer paths on this record.
     *
     * @param  array<mixed>  $components
     * @return array{fields: list<string>, omitted: array<string, string>}
     */
    protected function entries(array $components, string $prefix = '', ?string $blocked = null): array
    {
        $read = ['fields' => [], 'omitted' => []];

        foreach ($components as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            $reason = $blocked ?? ($component instanceof Entry
                ? $this->unreadable($component)
                : $this->visibility($component) ?? $this->elsewhere($component));
            $children = $this->children($component);

            if ($component instanceof Entry && $children === []) {
                $path = $prefix.$component->getName();

                if ($reason === null) {
                    $read['fields'][] = $path;
                } else {
                    $read['omitted'][$path] = $reason;
                }

                continue;
            }

            $nested = $this->entries(
                $children,
                $component instanceof Entry ? $prefix.$component->getName().'.' : $prefix,
                $reason,
            );

            $read['fields'] = [...$read['fields'], ...$nested['fields']];
            $read['omitted'] = [...$read['omitted'], ...$nested['omitted']];
        }

        return $read;
    }

    /** @return array<mixed> */
    protected function children(Component $component): array
    {
        try {
            $children = $component->getDefaultChildComponents();
        } catch (Throwable) {
            // Children built by a closure that needs a record; nothing to read.
            return [];
        }

        return $children instanceof Schema ? $children->getComponents(withHidden: true) : $children;
    }

    /**
     * Why a column or entry is left out: it shows an image, or it cannot be
     * read without a request. Null when it is read.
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
     * Why a component is not shown to everyone, or null when it is. Read
     * from its settings rather than by asking isHidden(), which would
     * evaluate a closure with nobody signed in and store that answer for
     * everyone.
     */
    protected function visibility(object $component): ?string
    {
        if (! property_exists($component, 'isHidden') || ! property_exists($component, 'isVisible')) {
            return 'its visibility cannot be read in this Filament release';
        }

        $hidden = $this->setting($component, 'isHidden');
        $visible = $this->setting($component, 'isVisible');

        if ($hidden instanceof Closure || $visible instanceof Closure
            || $this->setting($component, 'hiddenJs') !== null || $this->setting($component, 'visibleJs') !== null) {
            return 'its visibility is decided per request';
        }

        return $hidden === true || $visible === false ? 'it is hidden' : null;
    }

    /** A layout component that points its entries at a relation or another state path. */
    protected function elsewhere(object $component): ?string
    {
        return $this->setting($component, 'relationship') !== null || $this->setting($component, 'statePath') !== null
            ? 'it sits in a layout component that reads another record'
            : null;
    }

    /**
     * A protected setting on a Filament component. Filament offers getters
     * that evaluate these, and the point is not to evaluate them.
     */
    protected function setting(object $component, string $name): mixed
    {
        return property_exists($component, $name) ? (new ReflectionProperty($component, $name))->getValue($component) : null;
    }

    /** The words a description uses for the panel: `sources.filament.panel_names`, else "the <id> panel". */
    protected function panelWords(?Panel $panel): string
    {
        return $panel === null ? 'its panel' : $this->config->string("mcp-bridge.sources.filament.panel_names.{$panel->getId()}", "the {$panel->getId()} panel");
    }

    protected function describe(string $label, string $operation, ?Panel $panel, ?string $key): string
    {
        $where = $this->panelWords($panel);

        return $operation === 'list'
            ? 'List '.Str::plural($label)." as {$where} shows them in its table, a page at a time."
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
