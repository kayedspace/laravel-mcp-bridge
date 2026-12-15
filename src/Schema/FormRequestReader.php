<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Schema;

use Closure;
use Illuminate\Auth\AuthManager;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Contracts\ProvidesSchemaContext;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use RuntimeException;
use Spatie\LaravelData\Data;
use Throwable;

/**
 * Reads the rules off the FormRequest a controller action already type-hints,
 * so the agent-facing schema and the validation that will actually run come
 * from one declaration.
 *
 * The request is built the way the framework builds one, minus validation:
 * `createFrom` a blank request, a route bound to blank instances of the
 * models the signature type-hints, a stand-in user from the guard's provider,
 * and `rules()` called through the container. That is what lets a rule which
 * reads `$this->route('course')` or `$this->user()` be read at all, when the
 * manifest is compiled once for every user with no live request. What the
 * application itself has to start, such as a tenant, it starts in
 * `schema.context`.
 *
 * Build time only. Rules computed against a blank user and blank records are
 * right about shape and wrong about values (`unique()->ignore()`, a tenant's
 * `exists`, an `in:` that depends on a role), so nothing here may validate a
 * call. A `rules()` that still cannot be read gives no rules rather than a
 * failed build, and mcp-bridge:lint reports it with the exception.
 */
class FormRequestReader
{
    /**
     * The classes whose rules could not be read while recording, so the lint
     * can name them. Null when nobody is recording.
     *
     * @var array<class-string, Throwable>|null
     */
    protected ?array $failures = null;

    public function __construct(
        protected Container $container,
        protected AuthManager $auth,
        protected Repository $config,
    ) {}

    /**
     * The rules of the FormRequest the route's action type-hints, or of the
     * class #[McpInput] names, read against that route.
     *
     * @param  class-string|null  $class
     * @return array<string, string|array<int, mixed>>
     */
    public function rules(Route $route, ?string $class = null): array
    {
        $class ??= $this->formRequest($route);

        return $class === null ? [] : $this->rulesFor($class, $this->boundModels($route), $route);
    }

    /**
     * Read the rules of a named class: a FormRequest, a spatie/laravel-data
     * object, or anything else with a `rules()` method, such as an action.
     *
     * A data object is a rules source too: its properties and validation
     * attributes already say what a valid payload is, and it answers through
     * a static method rather than an instance.
     *
     * @param  class-string  $class
     * @param  array<string, class-string<Model>>  $models  route parameters to bind, by name
     * @return array<string, string|array<int, mixed>>
     */
    public function rulesFor(string $class, array $models = [], ?Route $route = null): array
    {
        try {
            return $this->read($class, $models, $route);
        } catch (Throwable $exception) {
            if ($this->failures !== null) {
                $this->failures[$class] = $exception;
            }

            return [];
        }
    }

    /**
     * The same reading, letting a failure through, for a caller that must
     * tell rules it could not read from a class that has none: an action
     * whose rules cannot be read is refused rather than served unvalidated.
     *
     * @param  class-string  $class
     * @param  array<string, class-string<Model>>  $models
     * @return array<string, string|array<int, mixed>>
     */
    public function read(string $class, array $models = [], ?Route $route = null): array
    {
        $rules = $this->inContext(function () use ($class, $models, $route): mixed {
            if (self::isData($class)) {
                // With a key for every property, because the resolver skips
                // a property that has a default and is absent from the
                // payload, and a schema has to describe the optional fields
                // as well as the required ones.
                return $class::getValidationRules($this->emptyPayload($class));
            }

            if (! method_exists($class, 'rules')) {
                return [];
            }

            // Not resolved through the container for a FormRequest: Laravel
            // hooks that resolution to run validateResolved(), which would
            // validate an empty request just to read its rules.
            $instance = is_subclass_of($class, FormRequest::class)
                ? $this->standIn($class, $models, $route)
                : $this->container->make($class);

            /** @var callable $rules */
            $rules = [$instance, 'rules'];

            return $this->container->call($rules);
        });

        return is_array($rules) ? $this->normalise($rules) : [];
    }

    /**
     * Run a reading and return the classes whose rules could not be read
     * during it, with what was thrown.
     *
     * @param  callable(): mixed  $read
     * @return array<class-string, Throwable>
     */
    public function failuresDuring(callable $read): array
    {
        $this->failures = [];

        try {
            $read();

            return $this->failures;
        } finally {
            $this->failures = null;
        }
    }

    /**
     * Whether a class is a spatie/laravel-data object, false when that
     * package is not installed.
     *
     * @phpstan-assert-if-true class-string<Data> $class
     */
    public static function isData(string $class): bool
    {
        return class_exists(Data::class) && is_subclass_of($class, Data::class);
    }

    /**
     * Public because the Filament source reads a resource's table, infolist
     * and forms in the same context, and one application context should
     * mean one place that starts it.
     *
     * @template TReturn
     *
     * @param  Closure(): TReturn  $read
     * @return TReturn
     */
    public function inContext(Closure $read): mixed
    {
        $class = $this->config->get('mcp-bridge.schema.context');

        if (! is_string($class) || $class === '') {
            return $read();
        }

        $context = $this->container->make($class);

        // Thrown rather than skipped: every reading would otherwise run
        // without the state it was configured to have, and the lint names
        // the classes that then fail.
        if (! $context instanceof ProvidesSchemaContext) {
            throw new RuntimeException("[{$class}] in schema.context does not implement ".ProvidesSchemaContext::class.'.');
        }

        return $context($read);
    }

    /**
     * The request as the framework would hand it to a controller, minus the
     * validation: the route it arrived on, bound to blank records, and a
     * blank user. Nothing here touches the container's request or the guard,
     * because the manifest can be compiled inside a live request.
     *
     * @param  class-string<FormRequest>  $class
     * @param  array<string, class-string<Model>>  $models
     */
    protected function standIn(string $class, array $models, ?Route $route): FormRequest
    {
        // A copy, because binding sets parameters on the route, and the
        // registered one is the router's.
        $route = $route === null ? new Route(['POST'], '/', []) : clone $route;
        $method = $route->methods()[0] ?? 'POST';

        // Bound to a path that matches nothing, which leaves it with no
        // parameters rather than unbound, so the records can be set on it.
        $route->bind(Request::create('/', $method));

        foreach ($models as $name => $model) {
            $route->setParameter($this->parameterName($route, $name), new $model);
        }

        $user = $this->standInUser();

        $request = $class::createFrom(Request::create('/'.ltrim($route->uri(), '/'), $method));
        $request->setContainer($this->container);
        $request->setRouteResolver(fn (): Route => $route);
        $request->setUserResolver(fn (): ?Authenticatable => $user);

        return $request;
    }

    /**
     * The route parameter a signature parameter binds to, found the way
     * implicit binding finds it: by name, then by its snake case.
     */
    protected function parameterName(Route $route, string $name): string
    {
        $names = $route->parameterNames();

        if (in_array($name, $names, true)) {
            return $name;
        }

        $snake = Str::snake($name);

        return in_array($snake, $names, true) ? $snake : $name;
    }

    /**
     * A blank instance of the model the first guard that can name one uses,
     * so `$this->user()->getKey()` is a null rather than a call on null.
     */
    protected function standInUser(): ?Authenticatable
    {
        foreach ($this->config->array('mcp-bridge.security.guards', []) as $guard) {
            $provider = is_string($guard) ? $this->config->get("auth.guards.{$guard}.provider") : null;
            $users = is_string($provider) ? $this->auth->createUserProvider($provider) : null;

            if ($users instanceof EloquentUserProvider) {
                return $users->createModel();
            }
        }

        return null;
    }

    /**
     * The models a route's action type-hints, by parameter name, which are
     * the records implicit binding would have put on the route.
     *
     * @return array<string, class-string<Model>>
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

            if ($type instanceof ReflectionNamedType && is_subclass_of($type->getName(), Model::class)) {
                $models[$parameter->getName()] = $type->getName();
            }
        }

        return $models;
    }

    /**
     * Every public property of a data object, as a payload of nulls.
     *
     * @param  class-string<Data>  $class
     * @return array<string, null>
     */
    protected function emptyPayload(string $class): array
    {
        $payload = [];

        foreach ((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic()) {
                $payload[$property->getName()] = null;
            }
        }

        return $payload;
    }

    /**
     * @param  array<array-key, mixed>  $rules
     * @return array<string, string|array<int, mixed>>
     */
    protected function normalise(array $rules): array
    {
        $normalised = [];

        foreach ($rules as $path => $rule) {
            if (! is_string($path)) {
                continue;
            }

            if (is_string($rule)) {
                $normalised[$path] = $rule;
            } elseif (is_array($rule)) {
                $normalised[$path] = array_values($rule);
            }
        }

        return $normalised;
    }

    /** @return class-string<FormRequest>|null */
    protected function formRequest(Route $route): ?string
    {
        try {
            $parameters = $route->signatureParameters(['subClass' => FormRequest::class]);
        } catch (Throwable) {
            return null;
        }

        foreach ($parameters as $parameter) {
            if (! $parameter instanceof ReflectionParameter) {
                continue;
            }

            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType) {
                /** @var class-string<FormRequest> $class */
                $class = $type->getName();

                return $class;
            }
        }

        return null;
    }
}
