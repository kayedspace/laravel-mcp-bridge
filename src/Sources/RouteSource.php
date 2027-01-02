<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Sources;

use Illuminate\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Contracts\ExecutesTools;
use KayedSpace\McpBridge\Contracts\ReadsDocumentation;
use KayedSpace\McpBridge\Contracts\Source;
use KayedSpace\McpBridge\Data\Declared;
use KayedSpace\McpBridge\Data\Documented;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\Refusal;
use KayedSpace\McpBridge\Data\RouteTarget;
use KayedSpace\McpBridge\Data\Safety;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Discovery\AttributeReader;
use KayedSpace\McpBridge\Discovery\Declarations;
use KayedSpace\McpBridge\Discovery\RouteFilter;
use KayedSpace\McpBridge\Discovery\ToolNamer;
use KayedSpace\McpBridge\Schema\SchemaBuilder;
use KayedSpace\McpBridge\Security\PolicyRequirement;
use ReflectionNamedType;
use ReflectionParameter;
use Throwable;

/**
 * HTTP routes as tools. The only source whose exposure follows the configured
 * mode, because a route arrives already wrapped in middleware, a guard, a
 * FormRequest and usually a policy, and a tool call inherits all of it.
 */
class RouteSource implements Source
{
    public function __construct(
        protected Router $router,
        protected RouteFilter $filter,
        protected ToolNamer $namer,
        protected AttributeReader $attributes,
        protected ReadsDocumentation $documentation,
        protected SchemaBuilder $schema,
        protected ExecutesTools $executor,
        protected Repository $config,
        protected PolicyRequirement $policies,
    ) {}

    public function key(): string
    {
        return 'route';
    }

    public function discover(): iterable
    {
        $candidates = [];

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            foreach ($this->filter->methodsFor($route) as $method) {
                $candidate = $this->candidate($route, $method);

                $candidates[$candidate->id] = $candidate;
            }
        }

        // Sorted so that an unchanged application always compiles to an
        // identical manifest, whatever order the router hands routes back in.
        ksort($candidates);

        return array_values($candidates);
    }

    public function schema(ToolCandidate $candidate): InputSchema
    {
        $route = $this->route($candidate);

        if ($route === null) {
            return InputSchema::empty();
        }

        $schema = $this->schema->forRoute($route, $candidate);
        $names = [
            ...$this->withheldInput($route->getName()),
            ...array_map(
                fn (array $param): string => $param['name'],
                array_filter($candidate->declared->params ?? [], fn (array $param): bool => $param['withhold'] ?? false),
            ),
        ];

        if ($names === []) {
            return $schema;
        }

        $fields = $schema->fields;

        foreach ($fields as $path => $field) {
            foreach ($names as $name) {
                // A list whose items hold the field goes whole: its items
                // carry no key, so a list sent would move saved values.
                $sent = self::sentAs($name, array_keys($schema->fields));

                if ($path === $sent || str_starts_with($path, "{$sent}.")) {
                    $fields[$path] = $field->hidden('route:withhold_input');

                    break;
                }
            }
        }

        return new InputSchema($fields);
    }

    /**
     * The fields `withhold_input` keeps from agents on this route, the
     * source's and the entry's, read now: at compile to hide them, and when
     * called to refuse them, so a name added holds before a recache.
     *
     * @return list<string>
     */
    protected function withheldInput(?string $routeName): array
    {
        $entry = $this->entry($routeName);

        return array_values(array_filter([
            ...$this->config->array('mcp-bridge.sources.route.withhold_input', []),
            ...(is_array($entry['withhold_input'] ?? null) ? $entry['withhold_input'] : []),
        ], 'is_string'));
    }

    /**
     * The argument an agent would send a field in: for a field of a list's
     * items, named with or without its `*`, the whole list.
     *
     * @param  list<string>  $paths  the tool's field paths
     */
    protected static function sentAs(string $name, array $paths): string
    {
        $flat = Field::unstarred($name);

        foreach ($paths as $path) {
            $list = strstr($path, '.*', true);

            if ($list !== false && Field::unstarred($path) === $flat) {
                return $list;
            }
        }

        // A field the rules do not describe: only its own `*` can say.
        $list = strstr($name, '.*', true);

        return $list === false ? $flat : $list;
    }

    public function validate(ToolCandidate $candidate): array
    {
        if ($candidate->meta['ignored'] ?? false) {
            return [Refusal::ignored($candidate->id)];
        }

        $policy = $this->policyRefusals($candidate);

        if ($policy !== []) {
            return $policy;
        }

        if ($candidate->meta['opted_in'] ?? false) {
            return [];
        }

        $mode = $this->config->string('mcp-bridge.mode', 'opt-in');

        $exposed = match ($mode) {
            'opt-out' => true,
            'read-only' => $candidate->safety?->readOnly === true,
            default => false,
        };

        return $exposed ? [] : [Refusal::notExposed($candidate->id, $mode)];
    }

    /**
     * Refuse a write whose model has no policy, when the application asked
     * for that.
     *
     * Stricter than Laravel's own default, where a route without a policy is
     * simply a route without a policy and the controller is trusted to have
     * thought about it. An endpoint agents reach is worth holding to a higher
     * bar than one a developer wrote a form for, and this is the switch for
     * saying so.
     *
     * Reads only bound models: a route that binds nothing has no model for a
     * policy to be missing from, and inventing one from the URI would refuse
     * tools over a guess.
     *
     * @return list<Refusal>
     */
    protected function policyRefusals(ToolCandidate $candidate): array
    {
        if (! $this->config->boolean('mcp-bridge.security.require_policy', false)) {
            return [];
        }

        if ($candidate->safety?->readOnly === true) {
            return [];
        }

        $route = $this->route($candidate);

        if ($route === null) {
            return [];
        }

        foreach ($this->boundModels($route) as $model) {
            $refusal = $this->policies->missingFor($model);

            if ($refusal !== null) {
                return [$refusal];
            }
        }

        return [];
    }

    /**
     * The models this route binds, by the same reflection the schema uses to
     * type them.
     *
     * @return list<class-string<Model>>
     */
    protected function boundModels(Route $route): array
    {
        try {
            $parameters = $route->signatureParameters(['subClass' => Model::class]);
        } catch (Throwable) {
            return [];
        }

        $models = [];

        foreach ($parameters as $parameter) {
            $type = $parameter instanceof ReflectionParameter ? $parameter->getType() : null;
            $name = $type instanceof ReflectionNamedType ? $type->getName() : null;

            if (is_string($name) && is_subclass_of($name, Model::class)) {
                $models[] = $name;
            }
        }

        return $models;
    }

    public function execute(ToolCall $call): SourceResult
    {
        return $this->withheldSent($call) ?? $this->executor->execute($call);
    }

    /**
     * A withheld field the agent sent anyway, refused by name rather than
     * dropped, so the agent learns the value it chose did not count.
     */
    protected function withheldSent(ToolCall $call): ?SourceResult
    {
        $target = $call->definition->target;
        $names = $target instanceof RouteTarget ? $this->withheldInput($target->routeName) : [];

        foreach ($call->definition->input->fields as $path => $field) {
            if (in_array('route:withhold_input', $field->origin, true)) {
                $names[] = $path;
            }
        }

        $errors = [];

        foreach ($names as $name) {
            $sent = self::sentAs($name, array_keys($call->definition->input->fields));

            if (Arr::has($call->arguments, $sent)) {
                $errors[$sent] = ["[{$sent}] is never taken from an agent here; leave it out."];
            }
        }

        return $errors === [] ? null : SourceResult::failed(422, ['message' => 'The input was not valid.', 'errors' => $errors]);
    }

    protected function candidate(Route $route, string $method): ToolCandidate
    {
        [$class, $action] = $this->action($route);

        $declarations = $class === null
            ? Declarations::none()
            : $this->attributes->read($class, $action);

        // What the API documentation already says, used only where this
        // package's own attributes say nothing.
        $documented = $class === null
            ? null
            : $this->documentation->read($class, $action);

        $entry = $this->entry($route->getName());
        $title = is_string($entry['title'] ?? null) && $entry['title'] !== '' ? $entry['title'] : null;
        $description = is_string($entry['description'] ?? null) && $entry['description'] !== '' ? $entry['description'] : null;

        return new ToolCandidate(
            source: $this->key(),
            id: $this->id($route, $method),
            target: new RouteTarget($method, $route->uri(), $route->getName(), $route->getDomain()),
            suggestedName: $this->namer->forRoute($route, $method, $declarations->tool?->name),
            // ?? short-circuits the whole left side, so the plain arrow is
            // safe here even though #[McpTool] may be absent.
            title: $title ?? $declarations->tool->title ?? $documented?->title,
            description: $description ?? $declarations->tool->description ?? $documented?->description,
            groups: $this->groups($declarations, $documented, $entry),
            safety: $this->safety($method)->with($declarations->safety),
            declarations: $declarations->raw,
            meta: [
                'opted_in' => $declarations->optedIn() || ($entry['tool'] ?? null) === true,
                'ignored' => $declarations->ignored || $documented?->excluded === true,
                'controller' => $class,
                'action' => $action,
            ],
            declared: $this->declared($declarations->toDeclared(), $entry),
            consequence: $method === 'DELETE' ? ToolCandidate::DELETES : null,
        );
    }

    /**
     * The route's entry in `mcp-bridge.routes`, which McpBridge::routes()
     * writes to as well.
     *
     * @return array<array-key, mixed>
     */
    protected function entry(?string $name): array
    {
        $entry = $name === null ? null : ($this->config->array('mcp-bridge.routes', [])[$name] ?? null);

        return is_array($entry) ? $entry : [];
    }

    /**
     * The attributes with the route's entry over them: the entry's message,
     * a confirmation when either asks for one, the scopes and abilities of
     * both. An entry adds to what the code asks and never takes any of it
     * away.
     *
     * @param  array<array-key, mixed>  $entry
     */
    protected function declared(Declared $declared, array $entry): Declared
    {
        $confirm = $entry['confirm'] ?? null;
        $message = is_string($confirm) && $confirm !== '' ? $confirm : null;

        return Declared::fromArray([
            ...$declared->toArray(),
            'confirm' => $confirm === true || $message !== null ? true : $declared->confirm,
            'confirm_message' => $message ?? $declared->confirmMessage,
            'scopes' => $this->added($declared->scopes, $entry, 'scopes'),
            'abilities' => $this->added($declared->abilities, $entry, 'abilities'),
        ]);
    }

    /**
     * What the code declares, with the names one list of the entry adds.
     *
     * @param  list<string>  $declared
     * @param  array<array-key, mixed>  $entry
     * @return list<string>
     */
    protected function added(array $declared, array $entry, string $list): array
    {
        return array_values(array_unique([...$declared, ...array_filter((array) ($entry[$list] ?? []), 'is_string')]));
    }

    /**
     * A documentation group names the tool's group when this package's own
     * grouping does not, so an app that already organises its docs gets the
     * same organisation for its tools.
     *
     * @param  array<array-key, mixed>  $entry
     * @return list<string>
     */
    protected function groups(Declarations $declarations, ?Documented $documented, array $entry): array
    {
        $groups = $this->added($declarations->groups, $entry, 'groups');

        if ($groups !== []) {
            return $groups;
        }

        return $documented?->group === null ? [] : [$documented->group];
    }

    /** @return array{0: class-string|null, 1: string|null} */
    protected function action(Route $route): array
    {
        $uses = $route->getActionName();

        if ($uses === '' || $uses === 'Closure') {
            return [null, null];
        }

        if (! Str::contains($uses, '@')) {
            /** @var class-string $uses */
            return [$uses, '__invoke'];
        }

        [$class, $method] = explode('@', $uses, 2);

        /** @var class-string $class */
        return [$class, $method];
    }

    protected function id(Route $route, string $method): string
    {
        $name = $route->getName();

        return $name === null || $name === ''
            ? "route:{$method} {$route->uri()}"
            : "route:{$name}:{$method}";
    }

    /** Inferred from the HTTP method, and overridden later by attributes. */
    protected function safety(string $method): Safety
    {
        return Safety::fromHttpMethod($method);
    }

    protected function route(ToolCandidate $candidate): ?Route
    {
        $target = $candidate->target;

        if (! $target instanceof RouteTarget) {
            return null;
        }

        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            if ($target->is($route) && in_array($target->method, $route->methods(), true)) {
                return $route;
            }
        }

        return null;
    }
}
