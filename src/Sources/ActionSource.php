<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Sources;

use Illuminate\Config\Repository;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Contracts\Source;
use KayedSpace\McpBridge\Data\ClassTarget;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\Safety;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Discovery\AttributeReader;
use KayedSpace\McpBridge\Discovery\ClassScanner;
use KayedSpace\McpBridge\Discovery\ToolNamer;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\ActionExecutor;
use KayedSpace\McpBridge\Schema\FormRequestReader;
use KayedSpace\McpBridge\Schema\ParameterMapper;
use KayedSpace\McpBridge\Schema\ParameterSchema;
use KayedSpace\McpBridge\Schema\RuleMapper;
use KayedSpace\McpBridge\Sources\Concerns\RefusesCandidates;
use KayedSpace\McpBridge\Sources\Concerns\TakesClassEntry;
use ReflectionMethod;
use Throwable;

/**
 * Action classes as tools: one use case per class, which is the shape a lot of
 * Laravel applications already organise their write paths in.
 *
 * An action that declares `rules()` is read from those rules, which is what
 * makes `lorisleiva/laravel-actions` work without this package depending on
 * it: the rules are the declaration, wherever they came from. An action
 * without them is read from its own signature. #[McpInput] names a
 * FormRequest or data object instead, for the common
 * `handle(Model $record, array $data, User $actor)` shape: its fields are the
 * input, the record is looked up by the id the agent sends, and the user is
 * whoever the code says it is.
 *
 * The same holds for `authorize()`. It is called at run time rather than
 * reimplemented, so an action behaves for an agent exactly as it does over
 * HTTP, and a package this one has never heard of gets the same treatment.
 */
class ActionSource implements Source
{
    use RefusesCandidates;
    use TakesClassEntry;

    /** The entry points an action class may offer, most specific first. */
    protected const METHODS = ['handle', '__invoke'];

    public function __construct(
        protected ClassScanner $scanner,
        protected ToolNamer $namer,
        protected AttributeReader $attributes,
        protected ParameterMapper $parameters,
        protected FormRequestReader $requests,
        protected RuleMapper $rules,
        protected ActionExecutor $executor,
        protected Repository $config,
    ) {}

    public function key(): string
    {
        return 'action';
    }

    public function discover(): iterable
    {
        $candidates = [];

        foreach ($this->scanner->in($this->paths(['app/Actions'])) as $class) {
            $method = $this->entryPoint($class);

            if ($method === null) {
                continue;
            }

            $candidate = $this->candidate($class, $method);

            $candidates[$candidate->id] = $candidate;
        }

        ksort($candidates);

        return array_values($candidates);
    }

    public function schema(ToolCandidate $candidate): InputSchema
    {
        $target = $candidate->target;

        if (! $target instanceof ClassTarget || $target->method === null) {
            return InputSchema::empty();
        }

        $signature = $this->parameters->forMethod($target->class, $target->method);
        $rules = $this->rulesOf($target->class, $target->method, $signature);

        if ($rules === []) {
            return $signature->input;
        }

        // Rules describe the input an action validates, which is a better
        // description of what it accepts than its signature: the signature
        // says what it needs, the rules say what is allowed. The records and
        // users the signature asks for are not input the rules describe, so
        // they come from the signature either way.
        $schema = InputSchema::empty();

        foreach (array_keys($signature->models) as $name) {
            $field = $signature->input->get($name);

            if ($field !== null) {
                $schema = $schema->with($field);
            }
        }

        foreach ($rules as $path => $rule) {
            $schema = $schema->with($this->rules->map((string) $path, $rule, WireIn::Constructor));
        }

        return $schema->sorted();
    }

    public function validate(ToolCandidate $candidate): array
    {
        return $this->refusals($candidate);
    }

    public function execute(ToolCall $call): SourceResult
    {
        return $this->executor->execute($call);
    }

    protected function settings(): Repository
    {
        return $this->config;
    }

    /** @param class-string $class */
    protected function entryPoint(string $class): ?string
    {
        foreach (self::METHODS as $method) {
            if (method_exists($class, $method)) {
                return $method;
            }
        }

        return null;
    }

    /** @param class-string $class */
    protected function candidate(string $class, string $method): ToolCandidate
    {
        $declarations = $this->attributes->read($class, $method);
        $signature = $this->parameters->forMethod($class, $method);

        // The signature is read whatever describes the input, because a user
        // parameter is a question about who acts, and rules cannot answer it.
        $unsupported = [
            ...$this->undeclaredUsers($signature->users, $declarations->params),
            ...$this->inputRefusals($class, $method, $signature, $declarations->input?->request),
        ];

        $entry = $this->entry($class);

        return new ToolCandidate(
            source: $this->key(),
            id: "action:{$class}",
            target: new ClassTarget($class, $method),
            suggestedName: $this->namer->forClass($class, $declarations->tool?->name),
            title: $declarations->tool?->title,
            description: $declarations->tool->description ?? $this->describe($class),
            groups: $declarations->groups,
            safety: $this->safety()->with($declarations->safety),
            declarations: $declarations->raw,
            meta: [
                'opted_in' => $declarations->optedIn(),
                'ignored' => $declarations->ignored || ($entry['exclude'] ?? null) === true,
                'class' => $class,
                'action' => $method,
                'unsupported' => $unsupported,
            ],
            declared: $this->declared($declarations->toDeclared(), $entry),
        );
    }

    /**
     * Why the input of this action cannot be served, if it cannot.
     *
     * Rules that cannot be read refuse the action, rather than degrading to
     * its signature: the executor validates with those same rules, and an
     * action served on the promise of validation it cannot run would run
     * unvalidated. An action read from its rules is otherwise buildable, as
     * the rules describe JSON and the container supplies its services; only
     * a signature read as the input has to be buildable from JSON throughout.
     *
     * @param  class-string  $class
     * @param  class-string|null  $request
     * @return list<string>
     */
    protected function inputRefusals(string $class, string $method, ParameterSchema $signature, ?string $request): array
    {
        if ($request === null) {
            try {
                $rules = method_exists($class, 'rules') ? $this->requests->read($class) : [];
            } catch (Throwable $exception) {
                return ['rules: they cannot be read, '.$exception::class.': '.$exception->getMessage()];
            }

            return $rules === [] ? $signature->unsupported : [];
        }

        $name = class_basename($request);

        try {
            $rules = $this->requests->read($request, $signature->models);
        } catch (Throwable $exception) {
            return ["#[McpInput({$name})]: its rules cannot be read, ".$exception::class.': '.$exception->getMessage()];
        }

        if ($rules === []) {
            return ["#[McpInput({$name})]: it reads as no rules, so nothing would be validated"];
        }

        $reasons = [];

        if (count($signature->arrays) !== 1) {
            $reasons[] = "#[McpInput({$name})]: {$method}() needs exactly one array parameter to receive the validated input, and has ".count($signature->arrays);
        }

        $parameters = array_map(fn ($parameter): string => $parameter->getName(), (new ReflectionMethod($class, $method))->getParameters());

        foreach (array_unique(array_map(fn (string $path): string => explode('.', $path, 2)[0], array_keys($rules))) as $field) {
            if (in_array($field, $parameters, true)) {
                $reasons[] = "#[McpInput({$name})]: its field [{$field}] is also a parameter of {$method}(), so one name would mean two things";
            }
        }

        return $reasons;
    }

    /**
     * The rules that describe the action's input: the class #[McpInput]
     * names, read against the records the signature binds, or the action's
     * own `rules()`. Empty when it has neither, and the signature describes it.
     *
     * @param  class-string  $class
     * @return array<string, string|array<int, mixed>>
     */
    protected function rulesOf(string $class, string $method, ParameterSchema $signature): array
    {
        $request = $this->attributes->read($class, $method)->input?->request;

        if ($request !== null) {
            return $this->requests->rulesFor($request, $signature->models);
        }

        return method_exists($class, 'rules') ? $this->requests->rulesFor($class) : [];
    }

    /** @param class-string $class */
    protected function describe(string $class): string
    {
        return Str::ucfirst(Str::lower(Str::headline(class_basename($class)))).'.';
    }

    /**
     * An action is a use case, so what it does is as opaque as a job. The
     * declaration decides, and nothing is inferred from the class name.
     */
    protected function safety(): Safety
    {
        return new Safety(readOnly: false, destructive: false, idempotent: false, openWorld: false);
    }
}
