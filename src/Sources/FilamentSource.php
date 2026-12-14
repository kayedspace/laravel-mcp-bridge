<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Sources;

use Closure;
use Filament\Facades\Filament;
use Filament\Infolists\Components\Entry;
use Filament\Panel;
use Filament\Resources\Pages\ListRecords;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Attributes\Paginate;
use KayedSpace\McpBridge\Contracts\Source;
use KayedSpace\McpBridge\Data\Declared;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\FilamentTarget;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\Refusal;
use KayedSpace\McpBridge\Data\Safety;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Data\Wire;
use KayedSpace\McpBridge\Discovery\ToolNamer;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\FilamentExecutor;
use KayedSpace\McpBridge\Query\QueryDefinition;
use KayedSpace\McpBridge\Query\QuerySchema;
use ReflectionObject;
use Throwable;

/**
 * Filament resources as read tools: a list and a get per configured
 * resource, answering what the resource's table and infolist show to the
 * same person in the panel.
 *
 * A resource carries no declaration of this package's, so like an OpenAPI
 * document its exposure and authority are written in configuration, one
 * resource at a time. What it does carry is its own query and its own
 * policy checks, and the tools go through both on every call.
 *
 * The fields are read here, once, from the table's columns and the
 * infolist's entries, and stored as names. Anything whose presence or value
 * Filament decides with a closure is left out rather than guessed: a closure
 * is asked about a person and a record, and neither exists at build time.
 */
class FilamentSource implements Source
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
        protected ToolNamer $namer,
        protected QuerySchema $queries,
        protected FilamentExecutor $executor,
        protected Repository $config,
    ) {}

    public function key(): string
    {
        return 'filament';
    }

    public function discover(): iterable
    {
        $candidates = [];

        foreach ($this->configured() as $resource => $settings) {
            foreach (['list', 'get'] as $operation) {
                $candidate = $this->candidate($resource, $settings, $operation);

                $candidates[$candidate->id] = $candidate;
            }
        }

        ksort($candidates);

        return array_values($candidates);
    }

    public function schema(ToolCandidate $candidate): InputSchema
    {
        if (($candidate->meta['operation'] ?? null) === 'list') {
            $max = $this->config->integer('mcp-bridge.output.max_items', 25);

            // The same paging a model list offers, so `page` and `per_page`
            // mean one thing whichever source a list came from.
            return $this->queries->forDefinition(
                new QueryDefinition(pagination: new Paginate(perPage: min(15, $max), max: $max)),
                $max,
            );
        }

        $key = $candidate->meta['key'] ?? null;

        if (! is_string($key) || $key === '') {
            return InputSchema::empty();
        }

        $label = $candidate->meta['label'] ?? 'record';

        return InputSchema::empty()->with(new Field(
            path: $key,
            type: ($candidate->meta['key_type'] ?? null) === 'int' ? FieldType::Integer : FieldType::String,
            required: true,
            description: 'Which '.(is_string($label) ? $label : 'record').' to read.',
            wire: new Wire(in: WireIn::Body, name: $key),
            origin: ['filament:key'],
        ));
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

    /**
     * `resources` lists resource classes, each with its settings. A class
     * listed with none is still a candidate, so the refusal for its missing
     * authority says what to add rather than the resource vanishing.
     *
     * @return array<string, array<array-key, mixed>>
     */
    protected function configured(): array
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

    /** @param array<array-key, mixed> $settings */
    protected function candidate(string $resource, array $settings, string $operation): ToolCandidate
    {
        $panel = $this->panel($settings);
        $problems = $this->problems($resource, $panel, $settings);
        $read = ['fields' => [], 'omitted' => []];
        $model = null;
        $key = null;

        if ($problems === [] && is_subclass_of($resource, Resource::class)) {
            $model = new ($resource::getModel());
            $key = FilamentExecutor::keyName($resource);

            try {
                $read = $this->read($resource, $operation);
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
            id: "filament:{$resource}:{$operation}",
            target: new FilamentTarget($resource, $panel?->getId() ?? '', $operation),
            suggestedName: $model === null ? null : $this->namer->forModel($model::class, $operation),
            description: $this->describe($label, $operation, $panel, $key),
            safety: Safety::readOnly(),
            meta: [
                'opted_in' => true,
                'ignored' => false,
                'class' => $resource,
                'operation' => $operation,
                'panel' => $panel?->getId(),
                'key' => $key,
                'key_type' => $model !== null && $key === $model->getKeyName() ? $model->getKeyType() : 'string',
                'label' => $label,
                'omitted' => $read['omitted'],
                'problems' => $problems,
            ],
            declared: new Declared(
                scopes: $this->strings($settings['scopes'] ?? null),
                abilities: $this->strings($settings['abilities'] ?? null),
                // The key first, so every row of a list carries what `get` takes.
                outputFields: $key === null ? [] : array_values(array_unique([$key, ...$read['fields']])),
            ),
        );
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

        if ($panel === null) {
            $named = $settings['panel'] ?? $this->config->get('mcp-bridge.sources.filament.panel');

            return [is_string($named) && $named !== ''
                ? "names the panel [{$named}], which is not registered"
                : 'has no panel to be read through: set sources.filament.panel, or make one panel the default'];
        }

        if (! in_array($resource, $panel->getResources(), true)) {
            return ["is not registered on the [{$panel->getId()}] panel"];
        }

        // Filament scopes a tenant's records with a global scope that only
        // filters once a request has named the tenant. A tool call names
        // none, so served it would list every tenant's records.
        if ($panel->hasTenancy()) {
            return ["belongs to the [{$panel->getId()}] panel, which scopes records to a tenant, and a tool call has no tenant to scope them to"];
        }

        return [];
    }

    /** @param array<array-key, mixed> $settings */
    protected function panel(array $settings): ?Panel
    {
        $id = $settings['panel'] ?? $this->config->get('mcp-bridge.sources.filament.panel');

        try {
            return is_string($id) && $id !== ''
                ? (Filament::getPanels()[$id] ?? null)
                : Filament::getDefaultPanel();
        } catch (Throwable) {
            // No panel is the default; the refusal says so.
            return null;
        }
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

        foreach ($table->getColumns() as $name => $column) {
            $reason = $this->unreadable($column);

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
     * Entries, walked through the layout around them. A repeatable entry's
     * children are paths under it; a layout component's visibility applies
     * to everything inside it.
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

            $reason = $blocked ?? $this->unreadable($component);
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
     * Why a column or entry cannot be read without a request, or null when
     * it can. Read from the component's own settings rather than by asking
     * isHidden(), which would evaluate a closure with nobody signed in and
     * store that answer for everyone.
     */
    protected function unreadable(object $component): ?string
    {
        $hidden = $this->setting($component, 'isHidden');
        $visible = $this->setting($component, 'isVisible');

        if ($hidden instanceof Closure || $visible instanceof Closure
            || $this->setting($component, 'hiddenJs') !== null || $this->setting($component, 'visibleJs') !== null) {
            return 'its visibility is decided per request';
        }

        if ($hidden === true || $visible === false) {
            return 'it is hidden';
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
     * A protected setting on a Filament component. Filament offers getters
     * that evaluate these, and the point is not to evaluate them.
     */
    protected function setting(object $component, string $name): mixed
    {
        $reflection = new ReflectionObject($component);

        return $reflection->hasProperty($name) ? $reflection->getProperty($name)->getValue($component) : null;
    }

    protected function describe(string $label, string $operation, ?Panel $panel, ?string $key): string
    {
        $where = $panel === null ? 'its panel' : "the [{$panel->getId()}] panel";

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
