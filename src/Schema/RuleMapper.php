<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Schema;

use BackedEnum;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Dimensions;
use Illuminate\Validation\Rules\Enum as EnumRule;
use Illuminate\Validation\Rules\Exists as ExistsRule;
use Illuminate\Validation\Rules\File as FileRule;
use Illuminate\Validation\Rules\In as InRule;
use Illuminate\Validation\Rules\NotIn as NotInRule;
use Illuminate\Validation\Rules\Unique as UniqueRule;
use KayedSpace\McpBridge\Contracts\MapsRules;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\Wire;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Uploads\Uploads;
use ReflectionMethod;
use ReflectionProperty;
use Throwable;
use UnitEnum;

/**
 * Translates one field's validation rules into the intermediate
 * representation.
 *
 * Anything the mapping cannot express is recorded on the field rather than
 * dropped or guessed at, so a schema is never wrong, only sometimes less
 * specific than the rules behind it.
 */
class RuleMapper
{
    protected const FORMATS = [
        'email' => 'email',
        'url' => 'uri',
        'uuid' => 'uuid',
        'ulid' => 'ulid',
        'ip' => 'ipv4',
        'date' => 'date',
    ];

    /** The rules only a file passes. */
    protected const FILE = ['file', 'image', 'mimes', 'mimetypes', 'extensions', 'dimensions'];

    /** The rules that hold a file as they hold a text, whose characters the sizes count where they count a file's kilobytes. */
    protected const SHARED = ['min', 'max', 'size', 'between', 'encoding'];

    /** @var list<MapsRules>|null */
    protected ?array $mappers = null;

    /** @var array<string, string> the labels of the form's fields, by path */
    protected array $labels = [];

    /** The state path the form's rules name its fields under, such as Livewire's `data.` */
    protected string $prefix = '';

    public function __construct(
        protected Repository $config,
        protected Container $container,
    ) {}

    /**
     * The mappers an application registered, resolved once because a mapper
     * is a reader and a manifest is compiled in one pass.
     *
     * A configured name that is not a mapper is skipped rather than thrown:
     * a typo should not stop a manifest building, and nothing an agent sees
     * depends on it.
     *
     * @return list<MapsRules>
     */
    protected function mappers(): array
    {
        if ($this->mappers !== null) {
            return $this->mappers;
        }

        $mappers = [];

        foreach ($this->config->array('mcp-bridge.schema.rule_mappers', []) as $mapper) {
            if (is_string($mapper) && is_a($mapper, MapsRules::class, true)) {
                $resolved = $this->container->make($mapper);

                if ($resolved instanceof MapsRules) {
                    $mappers[] = $resolved;
                }
            }
        }

        return $this->mappers = $mappers;
    }

    protected function mapper(mixed $rule): ?MapsRules
    {
        foreach ($this->mappers() as $mapper) {
            if ($mapper->handles($rule)) {
                return $mapper;
            }
        }

        return null;
    }

    /**
     * This mapper for the fields of one form, so a rule that compares a field
     * with another names the other by its label, and never by the state path
     * its rules are written against.
     *
     * @param  array<string, string>  $labels  by path, without the prefix
     */
    public function withLabels(array $labels, string $prefix = ''): static
    {
        $mapper = clone $this;
        $mapper->labels = $labels;
        $mapper->prefix = $prefix;

        return $mapper;
    }

    /**
     * @param  string|array<int, mixed>  $rules
     */
    public function map(string $path, string|array $rules, WireIn $in): Field
    {
        $parsed = $this->normalise($rules);
        $file = $this->file($parsed);

        // The id of a staged upload, never the file.
        $type = $file === [] ? $this->type($path, $parsed) : FieldType::String;

        $field = new Field(
            path: $path,
            type: $type,
            required: ($this->has($parsed, 'required') || $this->has($parsed, 'present')) && ! $this->has($parsed, 'sometimes'),
            nullable: $this->has($parsed, 'nullable'),
            format: $file === [] ? null : Uploads::FORMAT,
            wire: new Wire(in: $in, name: $this->wireName($path, $in)),
            origin: ['rules'],
            file: $file,
        );

        foreach ($parsed as $rule) {
            $field = $this->apply($field, $rule, $type);
        }

        // A mapper of the application's own can say that its rule takes one.
        return $field->format === Uploads::FORMAT && $field->file === [] ? $field->with(file: ['file']) : $field;
    }

    /**
     * What a file is held to, as the rules say it, when they ask for one:
     * their own words are for the agent, and these are for whoever receives
     * the file before the application does.
     *
     * @param  list<mixed>  $rules
     * @return list<string>
     */
    protected function file(array $rules): array
    {
        $named = fn (array $names): array => array_values(array_filter(
            $rules,
            fn (mixed $rule): bool => is_string($rule) && in_array(Str::before($rule, ':'), $names, true),
        ));

        return $named(self::FILE) === [] ? [] : array_values(array_unique(['file', ...$named([...self::FILE, ...self::SHARED])]));
    }

    /**
     * @param  string|array<int, mixed>  $rules
     * @return list<mixed>
     */
    protected function normalise(string|array $rules): array
    {
        if (is_string($rules)) {
            return array_values(array_filter(explode('|', $rules)));
        }

        $normalised = [];

        foreach (array_values($rules) as $rule) {
            array_push($normalised, ...match (true) {
                $this->mapper($rule) !== null => [$rule],
                $rule instanceof FileRule => $this->fileRules($rule),
                $rule instanceof Dimensions => [(string) $rule],
                default => [$rule],
            });
        }

        return $normalised;
    }

    /**
     * The rules a `File` rule stands for. It gives them to nobody but the
     * validator it makes for itself.
     *
     * @return list<mixed>
     */
    protected function fileRules(FileRule $rule): array
    {
        try {
            $rules = (new ReflectionMethod($rule, 'buildValidationRules'))->invoke($rule);
        } catch (Throwable) {
            $rules = [];
        }

        return ['file', ...array_filter($this->normalise(is_array($rules) ? array_values($rules) : []), fn (mixed $rule): bool => $rule !== 'file')];
    }

    /** @param list<mixed> $rules */
    protected function has(array $rules, string $name): bool
    {
        foreach ($rules as $rule) {
            if (is_string($rule) && Str::before($rule, ':') === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * The wildcard path describes each member's type. The parent field's
     * type determines whether those members are keyed or indexed.
     *
     * @param  list<mixed>  $rules
     */
    protected function type(string $path, array $rules): FieldType
    {
        foreach ($rules as $rule) {
            if (! is_string($rule)) {
                continue;
            }

            $name = Str::before($rule, ':');

            $type = match ($name) {
                'integer', 'int' => FieldType::Integer,
                'numeric', 'decimal' => FieldType::Number,
                'boolean', 'bool', 'accepted', 'declined' => FieldType::Boolean,
                'array' => FieldType::Object,
                'list' => FieldType::Array,
                default => null,
            };

            if ($type !== null) {
                return $type;
            }
        }

        return FieldType::String;
    }

    protected function apply(Field $field, mixed $rule, FieldType $type): Field
    {
        // Asked first, so an application can say what its own rule means and
        // can also correct how one of Laravel's is read, without replacing
        // the mapping for everything else.
        $mapper = $this->mapper($rule);

        if ($mapper !== null) {
            return $mapper->map($field, $rule);
        }

        if ($rule instanceof InRule) {
            return $this->withEnum($field, $this->inValues($rule));
        }

        if ($rule instanceof EnumRule) {
            return $this->withEnum($field, $this->enumValues($rule));
        }

        // Closures and custom rule objects carry logic no schema can express,
        // and a description never names the PHP class behind one.
        if (is_object($rule)) {
            $note = match (true) {
                $rule instanceof UniqueRule => 'it must not be taken already',
                $rule instanceof ExistsRule => 'it must be an existing one',
                $rule instanceof NotInRule => 'it must not be one of '.implode(', ', array_map(fn (string $value): string => trim($value, '"'), $this->csv(Str::after($rule->__toString(), 'not_in:')))),
                default => 'further checks run when it is sent',
            };

            return in_array($note, $field->unexpressible, true) ? $field : $this->unexpressible($field, $note);
        }

        if (! is_string($rule)) {
            return $field;
        }

        $name = Str::before($rule, ':');
        $argument = Str::contains($rule, ':') ? Str::after($rule, ':') : null;

        // The rule itself is said, because an agent that knows it picks a
        // file that passes.
        if ($field->file !== [] && in_array($rule, $field->file, true)) {
            return $this->unexpressible($field, $this->kilobytes($name, $this->csv($argument)) ?? $rule);
        }

        return match ($name) {
            'email', 'url', 'uuid', 'ulid', 'ip', 'date' => $this->withFormat($field, self::FORMATS[$name]),
            'in' => $this->withEnum($field, $this->csv($argument)),
            'min' => $this->withBound($field, $type, min: $argument),
            'max' => $this->withBound($field, $type, max: $argument),
            'size' => $this->withBound($field, $type, min: $argument, max: $argument),
            'between' => $this->between($field, $type, $argument),
            'regex' => $this->withPattern($field, $argument),
            'exists' => $this->exists($field, $argument),
            // Never the rule itself: its argument may be a Livewire state path.
            'confirmed', 'required_if', 'required_unless', 'required_with', 'required_with_all',
            'required_without', 'required_without_all', 'required_if_accepted', 'required_if_declined',
            'prohibited_if', 'prohibited_unless', 'prohibits', 'missing_if', 'missing_unless',
            'missing_with', 'missing_with_all', 'accepted_if', 'declined_if', 'same', 'different',
            'gt', 'gte', 'lt', 'lte', 'after', 'before', 'after_or_equal', 'before_or_equal',
            'date_equals', 'in_array', 'date_format' => $this->unexpressible($field, $this->words($field, $name, $argument) ?? 'further checks run when it is sent'),
            default => $field,
        };
    }

    /**
     * A rule that compares the field with another, or with a value, in plain
     * words, naming the other field as the form labels it. Null when its
     * argument does not read, so the caller falls back to the general words.
     */
    protected function words(Field $field, string $name, ?string $argument): ?string
    {
        $parts = array_map(fn (string $part): string => trim($part, '"'), $this->csv($argument));
        $first = $parts[0] ?? null;

        if ($name === 'confirmed') {
            return 'it must match '.$this->named($first ?? $field->path.'_confirmation');
        }

        if ($first === null) {
            return null;
        }

        // A date, a number or a value reads as itself: only a field has a label.
        $other = $this->named($first);
        $values = implode(' or ', array_slice($parts, 1));
        $is = $values === '' ? null : "{$other} is {$values}";
        $all = fn (string $joint): string => implode($joint, array_map($this->named(...), $parts));

        return match ($name) {
            'after' => "it must be after {$other}",
            'after_or_equal' => "it must be on or after {$other}",
            'before' => "it must be before {$other}",
            'before_or_equal' => "it must be on or before {$other}",
            'date_equals' => "it must be the same date as {$other}",
            'same' => "it must match {$other}",
            'different' => "it must differ from {$other}",
            'gt' => "it must be greater than {$other}",
            'gte' => "it must be at least {$other}",
            'lt' => "it must be less than {$other}",
            'lte' => "it must be at most {$other}",
            'in_array' => 'it must be one of the values of '.$this->named(Str::beforeLast($first, '.*')),
            'required_if' => $is === null ? null : "it is required when {$is}",
            'required_unless' => $is === null ? null : "it is required unless {$is}",
            'required_if_accepted' => "it is required when {$other} is accepted",
            'required_if_declined' => "it is required when {$other} is declined",
            'accepted_if' => $is === null ? null : "it must be accepted when {$is}",
            'declined_if' => $is === null ? null : "it must be declined when {$is}",
            'prohibited_if', 'missing_if' => $is === null ? null : "it must be left out when {$is}",
            'prohibited_unless', 'missing_unless' => $is === null ? null : "it must be left out unless {$is}",
            'prohibits' => 'when it is sent, '.$all(' and ').' must be left out',
            'required_with' => 'it is required when '.$all(' or ').' is sent',
            'required_with_all' => 'it is required when '.$all(' and ').' are all sent',
            'required_without' => 'it is required when '.$all(' or ').' is left out',
            'required_without_all' => 'it is required when '.$all(' and ').' are all left out',
            'missing_with' => 'it must be left out when '.$all(' or ').' is sent',
            'missing_with_all' => 'it must be left out when '.$all(' and ').' are all sent',
            'date_format' => 'it must be written in the format '.$argument,
            default => null,
        };
    }

    /**
     * Another field, by its label when the form gives one, else by the name
     * an agent sends it as: a Livewire state path never reaches a description.
     * A date such as `today` or a number has no label and reads as itself.
     */
    protected function named(string $reference): string
    {
        $path = (string) preg_replace('/^mountedActions\.\d+\.data\./', '', $reference);

        if ($this->prefix !== '' && str_starts_with($path, $this->prefix)) {
            $path = substr($path, strlen($this->prefix));
        }

        $label = $this->labels[$path] ?? null;

        return $label === null ? $path : rtrim($label, '.');
    }

    /** @param list<string> $values */
    protected function withEnum(Field $field, array $values): Field
    {
        if ($values === []) {
            return $field;
        }

        return $field->with(enum: $values);
    }

    protected function withFormat(Field $field, string $format): Field
    {
        return $field->with(format: $format);
    }

    protected function withPattern(Field $field, ?string $pattern): Field
    {
        if ($pattern === null || $pattern === '') {
            return $field;
        }

        // Only a delimited PCRE converts safely; anything exotic stays prose.
        if (! preg_match('#^/(.*)/[a-zA-Z]*$#', $pattern, $matches)) {
            return $this->unexpressible($field, "regex:{$pattern}");
        }

        return $field->with(pattern: $matches[1]);
    }

    protected function withBound(Field $field, FieldType $type, ?string $min = null, ?string $max = null): Field
    {
        $number = fn (?string $value): int|float|null => $value === null || ! is_numeric($value)
            ? null
            : ($type === FieldType::Number ? (float) $value : (int) $value);

        return $field->with(min: $number($min), max: $number($max));
    }

    protected function between(Field $field, FieldType $type, ?string $argument): Field
    {
        $parts = $this->csv($argument);

        if (count($parts) !== 2) {
            return $field;
        }

        return $this->withBound($field, $type, min: $parts[0], max: $parts[1]);
    }

    protected function exists(Field $field, ?string $argument): Field
    {
        $table = Str::before((string) $argument, ',');

        if ($table === '') {
            return $field;
        }

        $subject = Str::singular(Str::replace('_', ' ', $table));

        return $field->with(description: $field->description ?? "The id of an existing {$subject}.");
    }

    /**
     * A limit on a file's size with its unit, which the rule leaves out.
     *
     * @param  list<string>  $sizes
     */
    protected function kilobytes(string $rule, array $sizes): ?string
    {
        return match (true) {
            $rule === 'between' && count($sizes) === 2 => "between {$sizes[0]} and {$sizes[1]} KB",
            count($sizes) !== 1 => null,
            $rule === 'min' => "at least {$sizes[0]} KB",
            $rule === 'max' => "at most {$sizes[0]} KB",
            $rule === 'size' => "exactly {$sizes[0]} KB",
            default => null,
        };
    }

    protected function unexpressible(Field $field, string $rule): Field
    {
        return in_array($rule, $field->unexpressible, true) ? $field : $field->with(unexpressible: [...$field->unexpressible, $rule]);
    }

    /** @return list<string> */
    protected function inValues(InRule $rule): array
    {
        // In stringifies as `in:"a","b"`, which is the documented shape.
        return array_map(
            fn (string $value): string => trim($value, '"'),
            $this->csv(Str::after($rule->__toString(), 'in:')),
        );
    }

    /** @return list<string> */
    protected function enumValues(EnumRule $rule): array
    {
        try {
            $property = new ReflectionProperty($rule, 'type');
            $enum = $property->getValue($rule);

            if (! is_string($enum) || ! enum_exists($enum)) {
                return [];
            }

            return array_map(
                fn (UnitEnum $case): string => $case instanceof BackedEnum ? (string) $case->value : $case->name,
                $enum::cases(),
            );
        } catch (Throwable) {
            return [];
        }
    }

    /** @return list<string> */
    protected function csv(?string $argument): array
    {
        if ($argument === null || $argument === '') {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', $argument)), fn (string $v): bool => $v !== ''));
    }

    protected function wireName(string $path, WireIn $in): string
    {
        if ($in !== WireIn::Query || ! Str::contains($path, '.')) {
            return $path;
        }

        $segments = explode('.', $path);
        $first = array_shift($segments);

        return $first.implode('', array_map(fn (string $s): string => "[{$s}]", $segments));
    }
}
