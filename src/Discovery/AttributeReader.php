<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Discovery;

use KayedSpace\McpBridge\Attributes\McpAbility;
use KayedSpace\McpBridge\Attributes\McpConfirm;
use KayedSpace\McpBridge\Attributes\McpDeprecated;
use KayedSpace\McpBridge\Attributes\McpExample;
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
use KayedSpace\McpBridge\Support\ReadsAttributes;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;

/**
 * Reads the attributes on a class and one of its methods.
 *
 * This package's own attributes are instantiated, so their defaults and
 * named arguments apply. Foreign attributes are read by name and raw
 * arguments instead, which keeps a vendor package that is not installed from
 * breaking discovery, and lets laravel/mcp's safety annotations be read off a
 * controller method even though they declare TARGET_CLASS.
 */
class AttributeReader
{
    use ReadsAttributes;

    /** laravel/mcp owns these names, so they are consumed, never redeclared. */
    protected const SAFETY = [
        IsReadOnly::class => 'read_only',
        IsDestructive::class => 'destructive',
        IsIdempotent::class => 'idempotent',
        IsOpenWorld::class => 'open_world',
    ];

    /** @param class-string $class */
    public function read(string $class, ?string $method = null): Declarations
    {
        // A route action can name a class that no longer exists; discovery
        // degrades rather than throwing.
        if (! class_exists($class)) {
            return Declarations::none();
        }

        $reflection = new ReflectionClass($class);

        $targets = [$reflection];
        $target = $method !== null && $reflection->hasMethod($method) ? $reflection->getMethod($method) : null;

        if ($target !== null) {
            $targets[] = $target;
        }

        $ancestors = [];

        // Each parent and trait, after the method it declares that the one
        // read overrides. A trait's method reports the class using it as its
        // own, so the one read is told apart by where it is written.
        foreach ($this->ancestors($reflection) as $ancestor) {
            $overridden = $target !== null && $ancestor->hasMethod($target->getName()) ? $ancestor->getMethod($target->getName()) : null;

            if ($overridden !== null
                && $overridden->getDeclaringClass()->getName() === $ancestor->getName()
                && [$overridden->getFileName(), $overridden->getStartLine()] !== [$target->getFileName(), $target->getStartLine()]) {
                $ancestors[] = $overridden;
            }

            $ancestors[] = $ancestor;
        }

        return $this->collect($targets, $ancestors);
    }

    /**
     * The traits and parent classes of a class or trait, nearest first.
     *
     * @param  ReflectionClass<object>  $class
     * @return list<ReflectionClass<object>>
     */
    protected function ancestors(ReflectionClass $class): array
    {
        $ancestors = [];

        foreach ($class->getTraits() as $trait) {
            $ancestors = [...$ancestors, $trait, ...$this->ancestors($trait)];
        }

        $parent = $class->getParentClass();

        return $parent === false ? $ancestors : [...$ancestors, $parent, ...$this->ancestors($parent)];
    }

    /**
     * @param  list<ReflectionClass<object>|ReflectionMethod>  $targets
     * @param  list<ReflectionClass<object>|ReflectionMethod>  $ancestors
     */
    protected function collect(array $targets, array $ancestors = []): Declarations
    {
        $tool = null;
        $ignored = false;
        $input = null;
        $output = null;
        $confirm = null;
        $rateLimit = null;
        $timeout = null;
        $queue = null;
        $deprecated = null;
        $params = [];
        $examples = [];
        $scopes = [];
        $abilities = [];
        $inheritedScopes = [];
        $inheritedAbilities = [];
        $withhold = [];
        $groups = [];
        $safety = [];
        $raw = [];

        // A parent, a trait or an overridden method passes on only what
        // guards, so a subclass cannot drop it by not repeating it. Scopes
        // and abilities are kept apart: they guard an exposed tool, never
        // expose one.
        foreach ($ancestors as $ancestor) {
            $ignored = $ignored || $this->one($ancestor, McpIgnore::class) !== null;
            $withhold = [...$withhold, ...($this->one($ancestor, McpOutput::class)->withhold ?? [])];
            $confirm ??= $this->one($ancestor, McpConfirm::class);

            foreach ($this->many($ancestor, McpParam::class) as $param) {
                if ($param->withhold || $param->auditMask) {
                    $params[] = new McpParam($param->name, withhold: $param->withhold, auditMask: $param->auditMask);
                }
            }

            foreach ($this->many($ancestor, McpScope::class) as $scope) {
                $inheritedScopes[] = $scope->scope;
            }

            foreach ($this->many($ancestor, McpAbility::class) as $ability) {
                $inheritedAbilities[] = $ability->ability;
            }
        }

        // Class first, then method, so the method wins on every single value
        // while repeatable declarations accumulate.
        foreach ($targets as $target) {
            foreach ($target->getAttributes() as $attribute) {
                $raw[$attribute->getName()] = $attribute->getArguments();
            }

            $tool = $this->one($target, McpTool::class) ?? $tool;
            $ignored = $this->one($target, McpIgnore::class) !== null || $ignored;
            $input = $this->one($target, McpInput::class) ?? $input;
            $output = $this->one($target, McpOutput::class) ?? $output;
            // What one place withholds, a closer one does not give back.
            $withhold = [...$withhold, ...($this->one($target, McpOutput::class)->withhold ?? [])];
            $confirm = $this->one($target, McpConfirm::class) ?? $confirm;
            $rateLimit = $this->one($target, McpRateLimit::class) ?? $rateLimit;
            $timeout = $this->one($target, McpTimeout::class) ?? $timeout;
            $queue = $this->one($target, McpQueue::class) ?? $queue;
            $deprecated = $this->one($target, McpDeprecated::class) ?? $deprecated;

            $params = [...$params, ...$this->many($target, McpParam::class)];
            $examples = [...$examples, ...$this->many($target, McpExample::class)];

            foreach ($this->many($target, McpScope::class) as $scope) {
                $scopes[] = $scope->scope;
            }

            foreach ($this->many($target, McpAbility::class) as $ability) {
                $abilities[] = $ability->ability;
            }

            foreach ($this->many($target, McpGroup::class) as $group) {
                $groups[] = $group->group;
            }

            $safety = [...$safety, ...$this->safety($target)];
        }

        return new Declarations(
            tool: $tool,
            ignored: $ignored,
            input: $input,
            output: $output,
            confirm: $confirm,
            rateLimit: $rateLimit,
            timeout: $timeout,
            queue: $queue,
            deprecated: $deprecated,
            params: $params,
            examples: $examples,
            scopes: array_values(array_unique($scopes)),
            abilities: array_values(array_unique($abilities)),
            inheritedScopes: array_values(array_unique($inheritedScopes)),
            inheritedAbilities: array_values(array_unique($inheritedAbilities)),
            groups: array_values(array_unique($groups)),
            outputWithhold: array_values(array_unique($withhold)),
            safety: $safety,
            raw: $raw,
        );
    }

    /**
     * laravel/mcp's annotations are read from their arguments rather than
     * instantiated: they declare TARGET_CLASS, and newInstance() would refuse
     * one written on a controller method.
     *
     * @param  ReflectionClass<object>|ReflectionMethod  $target
     * @return array<string, bool>
     */
    protected function safety(ReflectionClass|ReflectionMethod $target): array
    {
        $safety = [];

        foreach (self::SAFETY as $attribute => $key) {
            $found = $target->getAttributes($attribute, ReflectionAttribute::IS_INSTANCEOF);

            if ($found === []) {
                continue;
            }

            $arguments = $found[0]->getArguments();
            $value = $arguments[0] ?? $arguments['value'] ?? true;

            $safety[$key] = (bool) $value;
        }

        return $safety;
    }
}
