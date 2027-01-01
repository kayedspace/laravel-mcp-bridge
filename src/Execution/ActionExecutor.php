<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use KayedSpace\McpBridge\Contracts\ExecutesTools;
use KayedSpace\McpBridge\Data\ClassTarget;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Discovery\AttributeReader;
use KayedSpace\McpBridge\McpBridgeManager;
use KayedSpace\McpBridge\Schema\FormRequestReader;
use KayedSpace\McpBridge\Schema\ParameterMapper;
use KayedSpace\McpBridge\Schema\ParameterSchema;
use KayedSpace\McpBridge\Support\Keys;
use KayedSpace\McpBridge\Uploads\UploadStore;
use ReflectionMethod;
use RuntimeException;
use Throwable;

/**
 * Runs an action class the way the application's own code does: validate with
 * its `rules()`, ask its `authorize()`, then call it through the container.
 *
 * Those two methods are called rather than reimplemented, which is what makes
 * an action behave for an agent exactly as it does over HTTP, and what lets an
 * action package this one has never heard of work anyway.
 *
 * Nothing here reads rules the way the manifest compiler does. Those readings
 * use a blank user and blank records, which is right about the shape of the
 * input and wrong about its values, so a call is validated by the action's
 * own `rules()` on the instance that will run, or by the real FormRequest
 * #[McpInput] names, built with the caller and the call's records.
 */
class ActionExecutor implements ExecutesTools
{
    public function __construct(
        protected Application $app,
        protected Container $container,
        protected ValidationFactory $validator,
        protected ParameterMapper $parameters,
        protected AttributeReader $attributes,
        protected SignatureRecords $records,
        protected McpBridgeManager $bridge,
        protected UploadStore $uploads,
    ) {}

    public function execute(ToolCall $call): SourceResult
    {
        $target = $call->definition->target;

        if (! $target instanceof ClassTarget || $target->method === null) {
            return SourceResult::failed(500, ['message' => 'This tool is not backed by an action.']);
        }

        $snapshot = StateSnapshot::capture($this->app);

        try {
            return $this->bridge->actingAs($call->actor, fn (): SourceResult => $this->run($target, $call));
        } catch (ValidationException $exception) {
            return SourceResult::failed(422, [
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], $exception);
        } catch (AuthorizationException $exception) {
            return SourceResult::failed(403, ['message' => $exception->getMessage()], $exception);
        } catch (ModelNotFoundException) {
            return SourceResult::failed(404, [
                'message' => 'One of the records this action needs does not exist.',
            ], null, ['code' => 'MCP_BRIDGE_NOT_FOUND']);
        } catch (Throwable $exception) {
            return SourceResult::failed(500, null, $exception);
        } finally {
            $snapshot->restore();
        }
    }

    protected function run(ClassTarget $target, ToolCall $call): SourceResult
    {
        $method = (string) $target->method;
        $action = $this->container->make($target->class);

        if (! is_object($action)) {
            return SourceResult::failed(500, ['message' => 'The action did not resolve to an object.']);
        }

        $signature = $this->parameters->forMethod($target->class, $method);
        $function = new ReflectionMethod($target->class, $method);

        // Before validation and authorize(), so both see the records the
        // call is about, and so no parameter is left for the container to
        // build blank.
        $records = $this->records->resolve($function, $signature, $call);

        $arguments = [
            ...$this->dataObjects($signature, $this->input($action, $target, $function, $signature, $call, $records)),
            ...$records,
        ];

        $this->authorize($action, $arguments);

        /** @var callable $callable */
        $callable = [$action, $method];

        return SourceResult::ok($this->container->call($callable, $arguments));
    }

    /**
     * What the agent sent, as the action takes it: validated by the request
     * #[McpInput] names or by the action's own `rules()`, and handed to its
     * one `array` parameter whole, or by name when its parameters are the
     * fields. An action without rules takes its signature's arguments.
     *
     * @param  array<string, object|null>  $records
     * @return array<string, mixed>
     */
    protected function input(
        object $action,
        ClassTarget $target,
        ReflectionMethod $function,
        ParameterSchema $signature,
        ToolCall $call,
        array $records,
    ): array {
        // Hidden fields are dropped before anything else looks at them, so
        // an action without rules is no more reachable than one with them.
        $arguments = $call->visibleArguments();

        // The file itself, as a browser's upload is, for the id of a staged one.
        foreach ($this->uploads->claimed($call) as $path => $file) {
            Arr::set($arguments, $path, $file);
        }

        $arguments = Keys::strings($arguments);

        $request = $this->attributes->read($target->class, $target->method)->input?->request;

        if ($request !== null) {
            // The source refused this action unless it has exactly one.
            return [$signature->arrays[0] => $this->validatedBy($request, $arguments, $call->actor, $records)];
        }

        $rules = $this->rules($action);

        if ($rules === []) {
            return $arguments;
        }

        // Keys the rules do not mention are dropped rather than forwarded: an
        // action's rules are its statement of what it accepts.
        $validated = Keys::strings($this->validator->make($arguments, $rules)->validate());

        $names = array_map(fn ($parameter): string => $parameter->getName(), $function->getParameters());
        $fields = array_map(fn (string $path): string => explode('.', $path, 2)[0], array_keys($rules));

        return count($signature->arrays) === 1 && array_intersect($fields, $names) === []
            ? [$signature->arrays[0] => $validated]
            : $validated;
    }

    /**
     * The action's own rules, from the instance that is about to run. Rules
     * that cannot be read refuse the call: running it unvalidated is the one
     * outcome nobody wrote.
     *
     * @return array<array-key, mixed>
     */
    protected function rules(object $action): array
    {
        if (! method_exists($action, 'rules')) {
            return [];
        }

        try {
            /** @var callable $callable */
            $callable = [$action, 'rules'];
            $rules = $this->container->call($callable);
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'The rules of ['.$action::class.'] could not be read, so the call was refused rather than run unvalidated.',
                previous: $exception,
            );
        }

        return is_array($rules) ? $rules : [];
    }

    /**
     * Validate with the class #[McpInput] names, as it validates over HTTP: a
     * FormRequest is built on a request carrying the arguments, the caller
     * and the call's records, and runs its own authorize(), rules() and
     * hooks; a data object runs its own validation.
     *
     * @param  class-string  $class
     * @param  array<string, mixed>  $arguments
     * @param  array<string, object|null>  $records
     * @return array<string, mixed>
     */
    protected function validatedBy(string $class, array $arguments, Authenticatable $actor, array $records): array
    {
        if (FormRequestReader::isData($class)) {
            $validated = $class::validate($arguments);

            return Keys::strings($validated instanceof Arrayable ? $validated->toArray() : $validated);
        }

        if (! is_subclass_of($class, FormRequest::class)) {
            throw new RuntimeException("[{$class}] in #[McpInput] is neither a FormRequest nor a data object.");
        }

        $route = (new Route(['POST'], '/', []))->bind(Request::create('/', 'POST'));

        foreach ($records as $name => $record) {
            $route->setParameter($name, $record);
        }

        // Beside the input and not in it, as a browser sends one.
        $files = array_filter(Arr::dot($arguments), fn (mixed $value): bool => $value instanceof UploadedFile);
        Arr::forget($arguments, array_keys($files));

        $request = $class::createFrom(Request::create('/', 'POST', $arguments, files: Arr::undot($files)));
        $request->setContainer($this->container);
        $request->setRedirector($this->container->make(Redirector::class));
        $request->setUserResolver(fn (): Authenticatable => $actor);
        $request->setRouteResolver(fn (): Route => $route);
        $request->validateResolved();

        return Keys::strings($request->validated());
    }

    /**
     * A parameter typed as a spatie/laravel-data object is built from the
     * flat arguments the agent sent, validated by the object's own rules,
     * which is the same validation `validateAndCreate()` gives a controller.
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function dataObjects(ParameterSchema $signature, array $arguments): array
    {
        foreach ($signature->data as $name => $class) {
            $arguments[$name] = $class::validateAndCreate($arguments);
        }

        return $arguments;
    }

    /**
     * An action's own authorize(), called through the container so it can take
     * what it needs. A false answer is a refusal, which is what the method
     * means wherever else it is used.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function authorize(object $action, array $arguments): void
    {
        if (! method_exists($action, 'authorize')) {
            return;
        }

        /** @var callable $callable */
        $callable = [$action, 'authorize'];

        if ($this->container->call($callable, $arguments) === false) {
            throw new AuthorizationException('This action is not allowed for the calling user.');
        }
    }
}
