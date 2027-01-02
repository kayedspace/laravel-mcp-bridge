<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Lint;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use KayedSpace\McpBridge\Attributes\AllowFields;
use KayedSpace\McpBridge\Attributes\AllowFilter;
use KayedSpace\McpBridge\Attributes\AllowInclude;
use KayedSpace\McpBridge\Attributes\AllowSort;
use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpAction;
use KayedSpace\McpBridge\Attributes\McpConfirm;
use KayedSpace\McpBridge\Attributes\McpGroup;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Attributes\McpInput;
use KayedSpace\McpBridge\Attributes\McpOutput;
use KayedSpace\McpBridge\Attributes\McpParam;
use KayedSpace\McpBridge\Attributes\McpQueue;
use KayedSpace\McpBridge\Attributes\McpRateLimit;
use KayedSpace\McpBridge\Attributes\McpScope;
use KayedSpace\McpBridge\Attributes\McpTimeout;
use KayedSpace\McpBridge\Attributes\McpTool;
use KayedSpace\McpBridge\Attributes\Paginate;
use KayedSpace\McpBridge\Attributes\QueryModel;
use KayedSpace\McpBridge\Contracts\ReadsDocumentation;
use KayedSpace\McpBridge\Contracts\Source;
use KayedSpace\McpBridge\Data\ClassTarget;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\Refusal;
use KayedSpace\McpBridge\Data\RouteTarget;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Discovery\AttributeReader;
use KayedSpace\McpBridge\Execution\FilamentActionRunner;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Schema\FormRequestReader;
use KayedSpace\McpBridge\Security\AuthorityRequirement;
use KayedSpace\McpBridge\Sources\SourceRegistry;

/**
 * Checks what this application would expose, before an agent does.
 *
 * The lint reads the sources rather than the compiled manifest, because the
 * question it answers is whether the declarations are right, and a stale
 * manifest would answer a different one.
 *
 * Everything it reports is developer-facing. Nothing here reaches an agent.
 */
class Linter
{
    public function __construct(
        protected SourceRegistry $sources,
        protected ReadsDocumentation $documentation,
        protected AttributeReader $attributes,
        protected PromptScanner $prompts,
        protected AuthorityRequirement $authority,
        protected ManifestCompiler $compiler,
        protected ManifestRepository $manifest,
        protected FormRequestReader $requests,
        protected Repository $config,
        protected Container $container,
    ) {}

    /**
     * @param  bool  $all  include the deliberate choices: what is not opted in, and what is ignored
     * @return list<Finding>
     */
    public function lint(bool $all = false, ?string $only = null): array
    {
        $findings = [];
        $claimed = [];
        $exposed = 0;
        // The names the route source found, when it ran.
        $routes = null;
        // The commands, jobs, actions and models that opt in.
        $classes = [];

        foreach ($this->sources->enabled() as $key => $source) {
            if ($only !== null && $key !== $only) {
                continue;
            }

            if ($key === 'filament') {
                $findings = [...$findings, ...$this->filamentScopes(), ...$this->filamentUnsupported()];
            }

            if ($key === 'route') {
                $routes = [];
            }

            foreach ($source->discover() as $candidate) {
                if ($routes !== null && $candidate->target instanceof RouteTarget && $candidate->target->routeName !== null) {
                    $routes[$candidate->target->routeName] = true;
                }

                if (in_array($key, ['command', 'job', 'action', 'model'], true) && ($candidate->meta['opted_in'] ?? false) === true) {
                    $classes[] = $candidate->meta['command'] ?? $candidate->meta['class'] ?? null;
                }

                // Said once of the page, whose actions may all be refused.
                foreach ($this->unreadOnPage($candidate) as $finding) {
                    if (! in_array($finding, $findings)) {
                        $findings[] = $finding;
                    }
                }

                // The same two questions the compiler asks, in the same
                // order, so the lint can never say a tool is fine when the
                // compiler would refuse it.
                $refusals = [
                    ...$source->validate($candidate),
                    ...$this->authority->refusals($key, $candidate),
                ];

                if ($refusals === []) {
                    $refusals = [
                        ...$this->compiler->limitRefusals($source, $candidate),
                        ...$this->authority->defaultScopeRefusals($candidate),
                        ...$this->compiler->pathRefusals($source, $candidate),
                    ];
                }

                if ($refusals !== []) {
                    $findings = [...$findings, ...$this->refused($candidate, $refusals, $all)];

                    continue;
                }

                $exposed++;
                $findings = [...$findings, ...$this->claim($source, $candidate, $claimed)];
                $findings = [...$findings, ...$this->exposed($source, $candidate)];
            }
        }

        // An entry for a route discovery never finds does nothing, and a typo
        // in an allow-list reads like a tool that was turned on.
        if ($routes !== null) {
            foreach (array_keys($this->config->array('mcp-bridge.routes', [])) as $name) {
                if (! isset($routes[$name])) {
                    $findings[] = Finding::warning(
                        'MCP_BRIDGE_LINT_UNKNOWN_ROUTE',
                        "routes.{$name}",
                        "No route named [{$name}] is discovered, so its entry changes nothing.",
                        'Check the name with php artisan route:list, and that the discovery settings let the route through.',
                    );
                }
            }
        }

        // One source holds only a part of what a server serves, and of the
        // classes an entry may name.
        if ($only === null) {
            $findings = [...$findings, ...$this->unknownClasses($classes), ...$this->tooManyTools()];
        }

        if ($exposed === 0) {
            $findings[] = Finding::warning(
                'MCP_BRIDGE_LINT_EMPTY',
                'manifest',
                'This application exposes no tools.',
                'Add #[McpTool] to an action. mcp-bridge:tools --refused lists what was found and why it is not exposed.',
            );
        }

        return $findings;
    }

    /**
     * An entry under `classes` that holds nothing back. Most are there to
     * take a tool out, and one with a typo leaves it served.
     *
     * @param  list<mixed>  $found
     * @return list<Finding>
     */
    protected function unknownClasses(array $found): array
    {
        $findings = [];

        foreach ($this->config->array('mcp-bridge.classes', []) as $class => $entry) {
            $unread = array_diff(array_keys(is_array($entry) ? $entry : []), ['exclude', 'confirm', 'rate_limit']);
            $problem = match (true) {
                ! in_array($class, $found, true) => "No command, job, action or model [{$class}] with #[McpTool] is found, so its entry changes nothing.",
                $unread !== [] => "The entry of [{$class}] has [".implode(', ', $unread).'], which is not read there.',
                default => null,
            };

            if ($problem !== null) {
                $findings[] = Finding::warning(
                    'MCP_BRIDGE_LINT_UNKNOWN_CLASS',
                    "classes.{$class}",
                    $problem,
                    'An entry takes exclude, confirm and rate_limit, and never serves a class: #[McpTool], #[McpScope] and #[McpAbility] on the class do. Check its name, and that its source is enabled.',
                );
            }
        }

        return $findings;
    }

    /**
     * Counted from a fresh compile, as everything else here is: a cached
     * manifest answers for the build that wrote it.
     *
     * @return list<Finding>
     */
    protected function tooManyTools(): array
    {
        $findings = [];
        $limited = array_filter($this->config->array('mcp-bridge.servers', []), fn (mixed $server): bool => is_array($server) && isset($server['max_tools']));

        foreach ($limited === [] ? [] : $this->manifest->limits($this->compiler->compile()->definitions) as $server => ['problem' => $problem]) {
            if ($problem !== null) {
                $findings[] = Finding::error(
                    'MCP_BRIDGE_LINT_TOO_MANY_TOOLS',
                    "servers.{$server}.max_tools",
                    "The server [{$server}] {$problem}. Every tool is still served.",
                    'Serve fewer, or raise the limit. php artisan mcp-bridge:tools --server='.$server.' lists them.',
                );
            }
        }

        return $findings;
    }

    /**
     * Under `expose = all`, a scope left unset refuses every tool of its
     * kind, each only a note or a warning, since nobody listed it. Said
     * once, as the one setting it is: for the source, when a panel is served
     * as the source says, and for each panel whose own entry says otherwise.
     *
     * @return list<Finding>
     */
    protected function filamentScopes(): array
    {
        $named = $this->config->get('mcp-bridge.sources.filament.panel');
        // Keyed by where each is set; a panel with no entry of its own is the source's.
        $places = [];

        foreach (is_array($named) ? $named : [$named] as $key => $value) {
            $places[is_int($key) || ! is_array($value) ? 'sources.filament' : "sources.filament.panel.{$key}"] ??= is_int($key) || ! is_array($value) ? [] : $value;
        }

        $findings = [];

        foreach ($places as $place => $own) {
            $setting = fn (string $key): mixed => Arr::has($own, $key) ? Arr::get($own, $key) : $this->config->get("mcp-bridge.sources.filament.{$key}");

            if ($setting('expose') !== 'all') {
                continue;
            }

            foreach (['read' => 'list and get', 'write' => 'action'] as $kind => $tools) {
                $scope = $setting("scopes.{$kind}");

                if (! is_string($scope) || $scope === '') {
                    $findings[] = Finding::error(
                        'MCP_BRIDGE_LINT_FILAMENT_SCOPE',
                        "{$place}.scopes.{$kind}",
                        "{$place}.expose is all and {$place}.scopes.{$kind} is not set, so no Filament {$tools} tool is served there unless its entry names its own scopes.",
                        "Set it to the scope a token needs for them, such as 'panel:{$kind}'.",
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * A Filament that lacks a member the source relies on refuses every
     * action and list of related records and leaves the other lists without
     * their inputs. Said once, since no entry is at fault and a panel served
     * whole would otherwise only have notes about it.
     *
     * @return list<Finding>
     */
    protected function filamentUnsupported(): array
    {
        $unsupported = $this->unsupportedFilament();

        return $unsupported === null ? [] : [Finding::error(
            'MCP_BRIDGE_LINT_FILAMENT_UNSUPPORTED',
            'sources.filament',
            "{$unsupported}, which this source relies on, so no Filament action or list of related records is served, and every other list has no search, sort, tab or filter.",
            ucfirst(FilamentActionRunner::REMEDY).'.',
        )];
    }

    /** Resolved only once the source is found, since without Filament it cannot be made. */
    protected function unsupportedFilament(): ?string
    {
        return $this->container->make(FilamentActionRunner::class)->unsupported();
    }

    /**
     * A candidate refused for being denied, or for lacking the authority a
     * non-HTTP source needs, is a declaration that will not work: the
     * developer meant to expose it. Not being opted in is a choice, so it is
     * only reported when asked for.
     *
     * @param  list<Refusal>  $refusals
     * @return list<Finding>
     */
    protected function refused(ToolCandidate $candidate, array $refusals, bool $all): array
    {
        $findings = [];

        foreach ($refusals as $refusal) {
            // Never a choice: it is only asked of a candidate that would
            // otherwise have been served, and somebody wrote the limit.
            if ($refusal->code === 'MCP_BRIDGE_INVALID_RATE_LIMIT') {
                $findings[] = Finding::error(
                    $refusal->code,
                    $candidate->id,
                    $refusal->message,
                    'Until it reads, the tool is not served, because served it would have no limit at all.',
                );

                continue;
            }

            if ($refusal->code === 'MCP_BRIDGE_INVALID_DEFAULT_SCOPES') {
                $findings[] = Finding::error(
                    $refusal->code,
                    $candidate->id,
                    $refusal->message,
                    'Until it reads, the tool is not served, because served it would ask for no scope at all.',
                );

                continue;
            }

            // The hint asserts the developer meant to expose this, so ask
            // whether they did rather than taking the refusal's word for it.
            // A command is refused for missing authority whether or not
            // anyone opted it in, so without this check an application with
            // the command source on failed its own lint over every Artisan
            // command the framework ships.
            // A Filament resource or action the configuration lists is one
            // somebody meant, so its refusal is an error. One that
            // `expose = all` found on the panel was asked for by nobody: a
            // resource that cannot be read is worth a warning, and an action
            // that cannot run headless is the panel being a panel.
            if ($refusal->code === 'MCP_BRIDGE_SOURCE_REFUSED' && $candidate->source === 'filament') {
                $listed = ($candidate->meta['listed'] ?? true) !== false;
                $operation = $candidate->meta['operation'] ?? null;
                // Whatever its entry says, the installed Filament serves none of these.
                $unsupported = in_array($operation, ['action', 'relation'], true) && $this->unsupportedFilament() !== null;
                // A page whose actions could not be listed hides every one of them.
                $resource = ! $unsupported && in_array($operation, ['list', 'get', 'page', 'relation'], true);

                if ($listed) {
                    $findings[] = Finding::error(
                        $refusal->code,
                        $candidate->id,
                        $refusal->message,
                        $unsupported
                            ? 'It is listed under sources.filament or declared on the resource, and no setting or declaration serves it on the installed Filament. '.ucfirst(FilamentActionRunner::REMEDY).'.'
                            : 'It is listed under sources.filament or declared on the resource, so something has to change: the configuration, the declaration or the resource.',
                    );
                } elseif ($operation === 'excluded') {
                    // Nobody means to serve it, so what it lacks to be a tool says nothing.
                    return [Finding::warning(
                        $refusal->code,
                        $candidate->id,
                        $refusal->message,
                        'sources.filament.expose is all, so what this entry or attribute was meant to switch off is served unless something else keeps it back. An entry is a page and an action, such as edit:delete, with the relationship between them for a relation manager, such as edit:notes:create.',
                    )];
                } elseif ($resource) {
                    $findings[] = Finding::warning(
                        $refusal->code,
                        $candidate->id,
                        $refusal->message,
                        'sources.filament.expose is all, so every resource on a panel sources.filament.panel names is served. Give it what the message says it lacks: a policy method, schema.context to start what its table needs, or an entry with its own settings; or switch it off with an entry carrying exclude.',
                    );
                } elseif (($candidate->meta['secrets'] ?? []) !== []) {
                    // Not the panel being a panel: an action that works, kept
                    // back only because of what it would take from an agent.
                    $findings[] = Finding::warning(
                        $refusal->code,
                        $candidate->id,
                        $refusal->message,
                        'sources.filament.expose is all, and this action would be served but for the secret its form asks for. Leave it out, or accept the field in an entry\'s accept_secrets if an agent should handle it.',
                    );
                } elseif (($candidate->meta['unfillable'] ?? []) !== []) {
                    // Refused by what the configuration keeps from an agent, not by the panel.
                    $findings[] = Finding::warning(
                        $refusal->code,
                        $candidate->id,
                        $refusal->message,
                        'sources.filament.expose is all, and this action would be served but for a field withhold_input names that its form requires. Leave the action out with exclude, or take the field out of withhold_input.',
                    );
                } elseif (($candidate->meta['unreadable'] ?? false) === true) {
                    // An action that works in the panel, lost to one closure.
                    $findings[] = Finding::warning(
                        $refusal->code,
                        $candidate->id,
                        $refusal->message,
                        'sources.filament.expose is all, and this action is not served because its form cannot be built when the manifest compiles, with nobody signed in and a blank record. Let its closures answer for one, such as `$record->created_at?->format(\'Y\')`, or leave the action out with exclude.',
                    );
                } elseif ($all) {
                    $findings[] = Finding::note($refusal->code, $candidate->id, $refusal->message);
                }

                continue;
            }

            if ($refusal->code === 'MCP_BRIDGE_SOURCE_REFUSED' && $this->optedIn($candidate)) {
                $findings[] = Finding::error(
                    $refusal->code,
                    $candidate->id,
                    $refusal->message,
                    'It carries #[McpTool], so something has to change: the declaration or the configuration.',
                );

                continue;
            }

            if ($all) {
                $findings[] = Finding::note($refusal->code, $candidate->id, $refusal->message);
            }
        }

        return $findings;
    }

    /**
     * Whether someone asked for this candidate, as opposed to discovery
     * having found it. A refusal without an ask is the configured default
     * doing its job, which is not a finding.
     */
    protected function optedIn(ToolCandidate $candidate): bool
    {
        return array_key_exists(McpTool::class, $candidate->declarations)
            || ($candidate->target instanceof RouteTarget && ($candidate->meta['opted_in'] ?? false) === true);
    }

    /**
     * Two candidates that want one name: the compiler keeps the first and
     * refuses the second, and the lint names both, because the developer
     * meant to expose both.
     *
     * @param  array<string, string>  $claimed
     * @return list<Finding>
     */
    protected function claim(Source $source, ToolCandidate $candidate, array &$claimed): array
    {
        $name = $this->compiler->nameFor($source, $candidate);

        if (isset($claimed[$name])) {
            return [Finding::error(
                'MCP_BRIDGE_LINT_COLLISION',
                $candidate->id,
                "Both [{$claimed[$name]}] and [{$candidate->id}] compile to the tool name [{$name}].",
                'Give one of them #[McpTool(name: ...)].',
            )];
        }

        $claimed[$name] = $candidate->id;

        return [];
    }

    /** @return list<Finding> */
    protected function exposed(Source $source, ToolCandidate $candidate): array
    {
        $findings = [];

        if ($candidate->description === null || $candidate->description === '') {
            $findings[] = Finding::warning(
                'MCP_BRIDGE_LINT_NO_DESCRIPTION',
                $candidate->id,
                'This tool has no description, so one is generated from its name and target.',
                'An agent picks a tool and fills its arguments from that text. Write it.',
            );
        }

        return [
            ...$findings,
            ...$this->unreadableRules($source, $candidate),
            ...$this->divergence($source, $candidate),
            ...$this->interactive($candidate),
            ...$this->advisoryTimeout($source, $candidate),
            ...$this->unvalidatedWrite($source, $candidate),
            ...$this->unreadAttributes($source, $candidate),
            ...$this->omittedFields($candidate),
        ];
    }

    /**
     * Fields a Filament tool leaves out whoever asks. The tool works and the
     * agent never sees the field, so nothing else would say so.
     *
     * @return list<Finding>
     */
    protected function omittedFields(ToolCandidate $candidate): array
    {
        $omitted = $candidate->meta['omitted'] ?? [];

        if (! is_array($omitted) || $omitted === []) {
            return [];
        }

        // What a list takes, as its source names it, beside the fields it shows.
        $inputs = array_filter(array_keys($omitted), fn (int|string $name): bool => preg_match('/^(search|table|(sort|filter)\..+)$/', (string) $name) === 1);

        // Said once per reason, with every field it covers: a resource
        // whose fields share one reason would otherwise repeat it per field.
        $byReason = [];

        foreach ($omitted as $name => $reason) {
            $byReason[is_string($reason) ? $reason : 'it cannot be read'][] = (string) $name;
        }

        $sentences = [];

        foreach ($byReason as $reason => $names) {
            // Only the leading pronoun follows the count: "its own query"
            // further on still means the panel's.
            $reason = count($names) === 1 ? (string) $reason : (string) preg_replace(
                ['/^(whether )?its /', '/^it is /', '/^it (\w+)s /'],
                ['$1their ', 'they are ', 'they $1 '],
                (string) $reason,
            );
            // A clause gives the reason; a noun phrase says what the field is.
            $joint = preg_match('/^(it|its|they|their|whether|the)\b/', $reason) === 1 ? 'because' : 'as';

            $sentences[] = ($sentences === [] ? "Left out of what the agent is given, {$joint} " : "Left out {$joint} ").$reason.': '.implode(', ', $names).'.';
        }

        return [Finding::note(
            'MCP_BRIDGE_LINT_FIELDS_OMITTED',
            $candidate->id,
            implode(' ', $sentences),
            implode(' ', array_filter([
                count($inputs) === count($omitted) ? null : 'A field hidden from everyone, hidden by JavaScript, computed by a closure or built for the record never reaches an agent. Give it a plain attribute, in a schema every record has, and a hidden() or visible() closure where only some people may see it, which is asked on every call.',
                $inputs === [] ? null : 'A list takes a filter that has a form field an agent can fill, and a search, sort or filter only on what an agent may read. Without it the list answers all the same, not narrowed by it.',
            ])),
        )];
    }

    /**
     * Which sources read each attribute. An attribute that nothing checks is
     * worse than none, because the developer believes it took effect.
     */
    protected const READ_BY = [
        McpInput::class => ['route', 'model', 'action'],
        McpQueue::class => ['job'],
        QueryModel::class => ['route', 'model'],
        AllowFilter::class => ['route', 'model'],
        AllowSort::class => ['route', 'model'],
        AllowInclude::class => ['route', 'model'],
        AllowFields::class => ['route', 'model'],
        Paginate::class => ['route', 'model'],
        McpAction::class => ['filament'],
    ];

    /**
     * What a Filament resource's attributes are read for: each is the form of
     * one setting of its entries, and #[McpTool] only opts it in.
     */
    protected const READ_ON_RESOURCE = [
        McpTool::class,
        McpIgnore::class,
        McpScope::class,
        McpAbility::class,
        McpOutput::class,
        McpParam::class,
        McpConfirm::class,
        McpRateLimit::class,
        McpGroup::class,
        McpAction::class,
    ];

    /**
     * What the attributes of a relation manager, or of a page that manages
     * related records, are read for: its list, which takes no field an
     * attribute shapes, and in #[McpAction], the buttons beside it.
     */
    protected const READ_ON_RELATED = [
        McpTool::class,
        McpIgnore::class,
        McpScope::class,
        McpAbility::class,
        McpOutput::class,
        McpConfirm::class,
        McpRateLimit::class,
        McpGroup::class,
        McpAction::class,
    ];

    /** @return list<Finding> */
    protected function unreadAttributes(Source $source, ToolCandidate $candidate): array
    {
        if ($source->key() === 'filament') {
            return $this->unreadOnResource($candidate);
        }

        $findings = [];

        foreach (self::READ_BY as $attribute => $sources) {
            if (array_key_exists($attribute, $candidate->declarations) && ! in_array($source->key(), $sources, true)) {
                $findings[] = Finding::warning(
                    'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE',
                    $candidate->id,
                    sprintf('#[%s] is read on %s tools and this is a %s tool, so it changes nothing here.', class_basename($attribute), implode(' and ', $sources), $source->key()),
                    'Remove it, or move the declaration to a source that reads it.',
                );
            }
        }

        $tool = $candidate->declarations[McpTool::class] ?? null;
        $operations = is_array($tool) ? ($tool['operations'] ?? $tool[3] ?? []) : [];
        $description = is_array($tool) ? ($tool['description'] ?? $tool[2] ?? null) : null;

        if ($operations !== [] && $source->key() !== 'model') {
            $findings[] = Finding::warning(
                'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE',
                $candidate->id,
                '#[McpTool(operations:)] narrows a model\'s operations and this is not a model, so it changes nothing here.',
                'Remove it.',
            );
        }

        if ($description !== null && $source->key() === 'model') {
            $findings[] = Finding::warning(
                'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE',
                $candidate->id,
                'A model produces one tool per operation, each describing itself, so #[McpTool(description:)] on a model is not read.',
                'Remove it; the operation names what the tool does.',
            );
        }

        // A param that names a field no source produced is a param on the
        // wrong path, except on a route, where it adds the field. A model's
        // params are checked against the model rather than one operation:
        // `owner_id` exists on create and not on list, and both are the
        // same declaration.
        if ($source->key() !== 'route') {
            $schema = $source->schema($candidate);
            $class = $candidate->target instanceof ClassTarget ? $candidate->target->class : null;
            $fillable = $source->key() === 'model' && $class !== null && is_subclass_of($class, Model::class)
                ? (new $class)->getFillable()
                : [];

            foreach ($candidate->declared->params ?? [] as $param) {
                if ($schema->get($param['name']) === null && ! in_array($param['name'], $fillable, true) && ! ($param['audit_mask'] ?? false)) {
                    $findings[] = Finding::warning(
                        'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE',
                        $candidate->id,
                        sprintf('#[McpParam(\'%s\')] names a field this tool does not have, so it changes nothing here.', $param['name']),
                        'Check the path, or remove it.',
                    );
                }
            }
        }

        return $findings;
    }

    /**
     * A resource's attributes that no setting of its entries reads, said once,
     * on its list. A resource makes a tool per operation and per action, each
     * naming and describing itself, so #[McpTool] takes no arguments there.
     * A list of related records carries the attributes of the class that
     * shows it, which are read the same way and for less.
     *
     * @return list<Finding>
     */
    protected function unreadOnResource(ToolCandidate $candidate): array
    {
        [$on, $read] = match ($candidate->meta['operation'] ?? null) {
            'list' => ['a Filament resource', self::READ_ON_RESOURCE],
            'relation' => ['what shows related records', self::READ_ON_RELATED],
            default => [null, []],
        };

        if ($on === null) {
            return [];
        }

        $findings = [];

        foreach ($candidate->declarations as $attribute => $arguments) {
            $ours = $this->isOurs($attribute);
            $unread = match (true) {
                $ours && ! in_array($attribute, $read, true) => sprintf('#[%s] is not read on %s, so it changes nothing here.', class_basename($attribute), $on),
                $attribute === McpTool::class && $arguments !== [] => $read === self::READ_ON_RESOURCE
                    ? '#[McpTool] on a Filament resource only opts it in: each of its tools names and describes itself, and its operations are always list and get.'
                    : '#[McpTool] on what shows related records only opts its list in, which names and describes itself.',
                $attribute === McpOutput::class && array_diff(array_keys($arguments), ['withhold', 2]) !== [] => sprintf('#[McpOutput] on %s reads only withhold: its fields are what the panel shows.', $on),
                default => null,
            };

            if ($unread !== null) {
                $findings[] = Finding::warning(
                    'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE',
                    $candidate->id,
                    $unread,
                    'Remove it, or say it with a setting that is read there.',
                );
            }
        }

        return $findings;
    }

    /**
     * What a page of a resource says beside its #[McpAction], which is all
     * that is read there, said of the page rather than of each action on it.
     *
     * @return list<Finding>
     */
    protected function unreadOnPage(ToolCandidate $candidate): array
    {
        ['beside' => $beside, 'class' => $class, 'page' => $page] = $candidate->meta + ['beside' => [], 'class' => null, 'page' => null];
        $findings = [];

        if (! is_array($beside) || ! is_string($class) || ! is_string($page)) {
            return [];
        }

        foreach ($beside as $attribute) {
            if (is_string($attribute) && $this->isOurs($attribute)) {
                $findings[] = Finding::warning(
                    'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE',
                    "filament:{$class}:{$page}",
                    sprintf('#[%s] is not read on a page of a Filament resource, so it changes nothing here.', class_basename($attribute)),
                    'Say it in the #[McpAction] it is about.',
                );
            }
        }

        return $findings;
    }

    /** One of this package's attributes, or an annotation it reads. */
    protected function isOurs(string $attribute): bool
    {
        return str_starts_with($attribute, 'KayedSpace\\McpBridge\\Attributes\\') || str_starts_with($attribute, 'Laravel\\Mcp\\Server\\Tools\\Annotations\\');
    }

    /**
     * Rules that throw when read leave the tool with none of the fields they
     * describe, so an agent sending them is refused as sending unknown
     * arguments. The reader degrades rather than failing the build; this is
     * where the developer learns why, with what was thrown.
     *
     * @return list<Finding>
     */
    protected function unreadableRules(Source $source, ToolCandidate $candidate): array
    {
        $findings = [];
        $schema = InputSchema::empty();

        foreach ($this->requests->failuresDuring(function () use ($source, $candidate, &$schema): void {
            $schema = $source->schema($candidate);
        }) as $class => $exception) {
            // schema.openapi described the inputs instead, so the tool takes
            // them: worth knowing, not worth failing a build over.
            if ($this->describedByOpenApi($schema)) {
                $findings[] = Finding::warning(
                    'MCP_BRIDGE_LINT_RULES_UNREADABLE',
                    $candidate->id,
                    sprintf(
                        'The rules of [%s] could not be read: %s: %s. Its inputs come from schema.openapi instead, and the application still validates them when called.',
                        $class,
                        $exception::class,
                        $exception->getMessage(),
                    ),
                    'Set schema.context to start what the rules need, such as a stand-in tenant, so the rules describe the tool again.',
                );

                continue;
            }

            $findings[] = Finding::error(
                'MCP_BRIDGE_LINT_RULES_UNREADABLE',
                $candidate->id,
                sprintf(
                    'The rules of [%s] could not be read: %s: %s. The tool has none of the fields they describe.',
                    $class,
                    $exception::class,
                    $exception->getMessage(),
                ),
                'Rules are read with a blank route model and a blank user. Set schema.context to start what else they need, such as a stand-in tenant.',
            );
        }

        return $findings;
    }

    protected function describedByOpenApi(InputSchema $schema): bool
    {
        foreach ($schema->fields as $field) {
            foreach ($field->origin as $origin) {
                if (str_starts_with($origin, 'openapi:')) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * A timeout is a budget, and only an HTTP client can hold a call to one.
     * A route, command, job or action runs in this process, where a declared
     * timeout shapes the description and the idempotency window and stops
     * nothing. Saying so here keeps a developer from reading the attribute
     * as a guarantee.
     *
     * @return list<Finding>
     */
    protected function advisoryTimeout(Source $source, ToolCandidate $candidate): array
    {
        if ($source->key() === 'openapi' || ! array_key_exists(McpTimeout::class, $candidate->declarations)) {
            return [];
        }

        return [Finding::note(
            'MCP_BRIDGE_LINT_TIMEOUT_ADVISORY',
            $candidate->id,
            'The timeout is advisory here: it tells the agent what to expect and bounds the idempotency window, and the call is not interrupted.',
            'Keep the work short, or queue it as a job and let job_status answer.',
        )];
    }

    /**
     * A model write built from `$fillable` and the casts has the database as
     * its only validator, and a database says what it refuses after the
     * fact, in words an agent cannot act on.
     *
     * @return list<Finding>
     */
    protected function unvalidatedWrite(Source $source, ToolCandidate $candidate): array
    {
        $operation = $candidate->meta['operation'] ?? null;

        if ($source->key() !== 'model' || ! in_array($operation, ['create', 'update'], true)) {
            return [];
        }

        if (($candidate->meta['rules'] ?? null) !== null) {
            return [];
        }

        return [Finding::warning(
            'MCP_BRIDGE_LINT_NO_RULES',
            $candidate->id,
            'This write validates nothing beyond what the database enforces.',
            'Name a FormRequest or a Data class with #[McpInput] on the model, so the schema says what is required and a bad value is refused with a reason.',
        )];
    }

    /**
     * Where a documentation attribute and an MCP attribute describe the same
     * field differently, the MCP attribute wins for the agent and the
     * documentation wins for the document, which means the REST docs and the
     * agent schema are telling two different stories about one parameter. One
     * of them is wrong, and which one is not this package's call.
     *
     * @return list<Finding>
     */
    protected function divergence(Source $source, ToolCandidate $candidate): array
    {
        $class = $candidate->meta['controller'] ?? null;
        $action = $candidate->meta['action'] ?? null;

        if (! is_string($class) || ! class_exists($class)) {
            return [];
        }

        $documented = $this->documentation->read($class, is_string($action) ? $action : null);

        if ($documented === null || $documented->input->isEmpty()) {
            return [];
        }

        $declared = $this->attributes->read($class, is_string($action) ? $action : null);
        $findings = [];

        foreach ($declared->params as $param) {
            $field = $documented->input->get($param->name);

            if ($field === null) {
                continue;
            }

            foreach ($this->disagreements($param->name, $param->description, $param->type, $field) as $message) {
                $findings[] = Finding::warning(
                    'MCP_BRIDGE_LINT_DIVERGENCE',
                    $candidate->id,
                    $message,
                    'The MCP attribute wins for the agent. Fix whichever one is out of date.',
                );
            }
        }

        return [...$findings, ...$this->hiddenDocumentation($documented->input, $source->schema($candidate), $candidate)];
    }

    /** @return list<string> */
    protected function disagreements(string $path, ?string $description, ?string $type, Field $documented): array
    {
        $messages = [];

        if ($description !== null && $documented->description !== null && $description !== $documented->description) {
            $messages[] = "[{$path}] is described as \"{$documented->description}\" in the API documentation "
                ."and \"{$description}\" for agents.";
        }

        if ($type !== null && $type !== $documented->type->value) {
            $messages[] = "[{$path}] is a {$documented->type->value} in the API documentation and a {$type} for agents.";
        }

        return $messages;
    }

    /**
     * A parameter the API documentation advertises but the agent never sees,
     * because something hid it: #[IgnoreParam], #[McpParam(hidden: true)] or
     * the fill_from_auth list.
     *
     * Usually deliberate, which is why it is a note. Worth printing because
     * the public documentation and the tool schema now promise different
     * things, and the reader of the docs cannot tell.
     *
     * @return list<Finding>
     */
    protected function hiddenDocumentation(InputSchema $documented, InputSchema $schema, ToolCandidate $candidate): array
    {
        $findings = [];

        foreach ($documented->fields as $path => $field) {
            if ($schema->get($path)?->hidden !== true) {
                continue;
            }

            $name = $field->wire->name ?? $path;

            $findings[] = Finding::note(
                'MCP_BRIDGE_LINT_HIDDEN_DOC',
                $candidate->id,
                "The API documentation declares [{$name}], which agents never see because it is hidden.",
                'Deliberate if it was ignored or filled from the authenticated user.',
            );
        }

        return $findings;
    }

    /**
     * @return list<Finding>
     */
    protected function interactive(ToolCandidate $candidate): array
    {
        $class = $candidate->meta['command'] ?? null;

        if (! is_string($class) || ! class_exists($class)) {
            return [];
        }

        $findings = [];

        foreach ($this->prompts->scan($class) as $prompt) {
            $findings[] = Finding::error(
                'MCP_BRIDGE_LINT_INTERACTIVE',
                $candidate->id,
                "This command calls {$prompt['method']}() at {$class}:{$prompt['line']}, and an agent cannot answer a prompt.",
                'Add an option for it, or keep the command out of the tool list with #[McpIgnore].',
            );
        }

        return $findings;
    }
}
