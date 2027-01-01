<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use BackedEnum;
use Closure;
use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\Builder as BlockList;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Field as FormField;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\KeyValue;
use Filament\Forms\Components\Repeater;
use Filament\Resources\Pages\Page;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\StateCasts\KeyValueStateCast;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\FilamentItem;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use ReflectionProperty;
use stdClass;

/**
 * One call's answers, given to one form the way a person fills it in.
 *
 * Filament fills a form from a record, or takes what a browser typed, and a
 * browser only types into what it is shown. An agent sends every answer at
 * once, for a form it cannot see, so what it may fill is asked here: field by
 * field as the answers go in, and once more when all of them are, since an
 * answer or its hook can bring a field into the form, show it or close it.
 *
 * A field is spoken of by two paths. Its state path is where the form keeps
 * it, a list's item under a key of Filament's own. Its name is what the
 * application's settings call it, `lines.price`, with neither the item's key
 * nor the `data` a Builder keeps a block's answers in.
 */
class FilamentAnswers
{
    /**
     * What was sent for each item of the lists answered, by the list's state
     * path and the item's key: the answers, what the saved item it is had, or
     * null for a new one, what it had there before, what it holds with the
     * answers set and no hook run, and whether the form took every one of
     * them then.
     *
     * @var array<string, array<array-key, array{sent: array<array-key, mixed>, had: array<array-key, mixed>|null, before: array<array-key, mixed>, set: array<array-key, mixed>, taken: bool, kept: array<array-key, mixed>}>>
     */
    protected array $items = [];

    /** @var array<string, array<string, array<string, true>>> what is empty in the items a list had and no field holds, by the list's name and the item's type */
    protected array $empties = [];

    /** @var array<string, array<string, bool>> whether a saved item of a list is none of those sent, by the list's name and its state path */
    protected array $untold = [];

    /** @var array<string, array{list<array<array-key, mixed>>, mixed, string|null}> each list as it was last filled, by its state path: what the form held around it, what it holds, and why it is refused */
    protected array $filled = [];

    /** @var array<string, array<array-key, true>> the answers given with their hooks, by where the form or the item keeps them */
    protected array $given = [];

    /** @var array<string, array<array-key, mixed>> what the form held around each list when its items were answered, by the list's state path */
    protected array $around = [];

    /** @var array<string, true> the lists whose items have a Hidden field of a name no agent sends */
    protected array $guarded = [];

    /** @var array<string, mixed> what each list held before it was answered, by its state path */
    protected array $lists = [];

    /** @var array<string, array{array<array-key, mixed>, array<string, Component>}> the fields of each list, by its state path, with what the form held around it when they were asked for */
    protected array $listed = [];

    /** @var array<string, list<string>> the fields no agent fills of each item that was there, by the list's name and the item's key, before any answer */
    protected array $shut = [];

    /** @var array<string, array<array-key, mixed>> each value a list of a form that starts with its defaults was told to start with, by its state path */
    protected array $defaults = [];

    /** @var array<string, true> the names of the answers the audit trail keeps to itself */
    protected array $masked = [];

    /** @var array<string, string> the name of a field an agent can fill in the saved items of a list and no tool shows, by the list's state path */
    protected array $unseen = [];

    /** @var array<string, string> why a list sent is not one its field takes, by its state path, kept until every other answer is in and is asked about too */
    protected array $misshapen = [];

    /** Whether an answer was refused for what it or its field is, which no other answer changes. */
    protected bool $barred = false;

    /**
     * @param  array<string, list<TemporaryUploadedFile>>  $files  what was sent for each file field, by its name
     * @param  list<string>  $takesFiles  the names of the fields the tool takes files for
     * @param  list<string>  $withheld  the names no agent fills
     * @param  list<string>  $unshown  the names the resource withholds from what its tools answer
     * @param  list<string>  $accepted  the names of the secrets the entry takes anyway
     * @param  list<string>  $actors  the names filled from the signed-in person
     * @param  bool  $recordless  whether the form makes a record rather than changing one
     * @param  bool  $isStarted  whether nothing fills the form but its own defaults
     * @param  bool  $perRecord  whether the form is built for the record, so the tool could not name its fields
     */
    public function __construct(
        protected FilamentActionRunner $runner,
        protected Page|RelationManager $livewire,
        protected Schema $schema,
        protected string $prefix,
        protected array $files,
        protected array $takesFiles,
        protected array $withheld,
        protected array $unshown,
        protected array $accepted,
        protected array $actors,
        protected int|string|null $actor,
        protected bool $recordless,
        protected bool $isStarted,
        protected bool $perRecord,
    ) {}

    /**
     * Gives the form every answer, and leaves each field that was sent none
     * as it is. Filling the whole form again would hydrate each a second
     * time: formatStateUsing() would format what it has formatted already,
     * and a relationship would load its saved choices over those answered.
     *
     * Every answer is set first, so a condition or a hook that reads a later
     * one finds it, then each again in the form's order, its
     * afterStateUpdated fired before the next. A live field that resets a
     * later one therefore resets it before the later answer is given, not
     * after.
     *
     * A file field nobody sent a file for is nobody's answer: whatever a
     * hook makes of it meanwhile, it goes into the save as the form held it.
     *
     * @param  array<array-key, mixed>  $sent
     * @param  array<string, list<mixed>>  $filled  what the form was filled with for a file field, by state path, before the field made its own of it: the value alone in a list, or an empty one where there was none
     * @param  bool  $fires  whether the hooks run. They are the application's code and can write, so a form filled only for its confirmation runs none, and refuses only what no hook could open
     *
     * @throws ValidationException
     */
    public function give(array $sent, array $filled = [], bool $fires = true): void
    {
        $kept = [];

        foreach ($this->schema->getFlatFields(withHidden: true) as $component) {
            if ($this->runner->holdsFile($component)) {
                $kept[(string) $component->getStatePath()] = $component->getRawState();
            }
        }

        // Nothing sent for a file field is no answer, so an empty input
        // never drops the file there is.
        foreach ($this->takesFiles as $name) {
            if (in_array(Arr::get($sent, $name), [null, '', []], true)) {
                Arr::forget($sent, $name);
            }
        }

        $held = self::values($this->schema);
        $fields = self::answerable($this->schema, $this->prefix);
        $open = array_keys(array_filter($fields, self::isFillable(...)));
        $this->shut(array_intersect_key($fields, $this->sent($fields, $sent)), '');

        foreach ($fires ? [false, true] : [false] as $isFiring) {
            try {
                $this->answer($this->schema, $this->prefix, '', $sent, $held, $isFiring);
            } catch (ValidationException $why) {
                // The rest is asked about as the form stands, for what of it
                // is a secret by now.
                $this->schema->clearCachedChildSchemas();
                $this->refused($this->schema, $this->prefix, '', $sent, $held, $open);

                throw $why;
            }

            $this->barred = false;
            $this->masked = [];
            $refused = $this->refused($this->schema, $this->prefix, '', $sent, $held, $open);

            // One closed for now can be opened by a hook. One that is never
            // an agent's is refused before any hook runs.
            if ($refused !== [] && ($isFiring || $this->barred)) {
                throw ValidationException::withMessages(array_combine(array_map(self::plain(...), array_keys($refused)), array_map(fn (string $why): array => [$why], $refused)));
            }
        }

        $received = array_map(fn (string $name): string => $this->prefix.$name, array_keys($this->files));

        // The list around a file first, whose items the next ones are in.
        foreach (array_diff_key($kept, array_flip($received)) as $path => $state) {
            $livewire = $this->livewire;
            data_set($livewire, $path, $state);
        }

        $this->leaveFiles($this->schema, $received, $filled);
    }

    /**
     * Keeps what no agent fills of the items of these lists as the form
     * opens, since an answer outside a list can open a field of every item.
     *
     * @param  array<array-key, FormField>  $fields
     */
    protected function shut(array $fields, string $within): void
    {
        foreach ($fields as $path => $list) {
            $name = self::name($within, (string) $path);

            foreach ($list instanceof Repeater || $list instanceof BlockList ? $list->getItems() : [] as $key => $item) {
                $this->shut["{$name}.{$key}"] = array_map(strval(...), array_keys($this->closed($item)));
                $this->shut(self::answerable($item, $item->getStatePath().'.'), "{$name}.");
            }
        }
    }

    /**
     * The names of the secrets among the answers, and of those the form has
     * no field for, whose value could be one meant for another form.
     *
     * @return list<string>
     */
    public function masked(): array
    {
        return array_keys($this->masked);
    }

    /**
     * Why no agent answers a field of this name, whatever the field is, or
     * null when the name keeps it from nobody. Asked before what it holds:
     * whether a guess at a Hidden secret is right is not told either.
     */
    public function barsName(string $name): ?string
    {
        return match (true) {
            array_filter($this->withheld, fn (string $one): bool => $name === $one || str_starts_with($name, "{$one}.")) !== [] => "[{$name}] is never taken from an agent here; leave it out.",
            in_array($name, $this->actors, true) => "[{$name}] is filled from the signed-in user, never sent.",
            ! in_array($name, $this->accepted, true) && ($reason = $this->runner->secretName($name)) !== null => self::isSecret($name, $reason),
            default => null,
        };
    }

    /**
     * The field at a path of the form as it stands, whether a person could
     * fill it there, which nobody can in a list that is closed, and its name.
     *
     * @return array{FormField, bool, string}|null
     */
    public static function find(Schema $schema, string $prefix, string $path, bool $isOpen = true, string $within = ''): ?array
    {
        $fields = self::answerable($schema, $prefix);

        if (isset($fields[$path])) {
            return [$fields[$path], $isOpen && self::isFillable($fields[$path]), self::name($within, $path)];
        }

        foreach ($fields as $name => $list) {
            if (! ($list instanceof Repeater || $list instanceof BlockList) || ! str_starts_with($path, "{$name}.")) {
                continue;
            }

            foreach ($list->getItems() as $item) {
                $at = $item->getStatePath().'.';

                if (str_starts_with($prefix.$path, $at)) {
                    return self::find($item, $at, substr($prefix.$path, strlen($at)), $isOpen && self::isFillable($list), self::name($within, $name).'.');
                }
            }
        }

        return null;
    }

    /**
     * The form's fields an answer can be for, by path. A list's items are
     * its answer, so nothing inside one is named here. Of two fields that
     * share a path, each shown for some answers, the one shown is meant.
     * Walked rather than read from getFlatFields(), which keeps the list it
     * made before the first answer.
     *
     * @return array<string, FormField>
     */
    public static function answerable(Schema $schema, string $prefix): array
    {
        $fields = [];

        foreach ($schema->getComponents(withActions: false, withHidden: true) as $component) {
            if (! $component instanceof Component) {
                continue;
            }

            $path = (string) $component->getStatePath();
            $found = $component instanceof FormField ? [str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $path => $component] : [];

            foreach ($component instanceof Repeater || $component instanceof BlockList ? [] : $component->getChildSchemas(withHidden: true) as $child) {
                $found += self::answerable($child, $prefix);
            }

            foreach ($found as $name => $field) {
                if (! isset($fields[$name]) || ! self::isShown($fields[$name])) {
                    $fields[$name] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * Whether a person could fill the field in the form as it stands. One
     * that is only read is shown a value it saves and nobody types.
     */
    public static function isFillable(FormField $field): bool
    {
        return ! $field instanceof Hidden
            && self::isShown($field)
            && ! $field->isDisabled()
            && ! (method_exists($field, 'isReadOnly') && $field->isReadOnly());
    }

    /**
     * Whether the form shows a field: Filament asks a component about itself
     * alone, and a layout around it can be what is hidden. Not past the list
     * an item belongs to, which is an answer of its own.
     */
    protected static function isShown(FormField $field): bool
    {
        for ($node = $field; $node !== null && ($node === $field || ! ($node instanceof Repeater || $node instanceof BlockList)); $node = $node->getContainer()->getParentComponent()) {
            if ($node->isHidden() || $node->getContainer()->isHidden()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the form saves what a field holds as it stands. A layout that
     * is not saved takes the fields in it along, and Filament asks a
     * component about itself alone here as well.
     */
    protected static function isSaved(FormField $field): bool
    {
        for ($node = $field; $node !== null && ($node === $field || ! ($node instanceof Repeater || $node instanceof BlockList)); $node = $node->getContainer()->getParentComponent()) {
            if (! $node->isDehydrated()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Gives a form, or an item of a list, each answer it takes as it stands.
     * A field that is closed is asked again after the others, and never
     * opened by what was sent for it.
     *
     * An answer the form holds already is no change, and a browser sends
     * none: its hook, such as one that clears what depends on it, stays
     * quiet. What an agent does not fill is not given again, so what a hook
     * works out for it stands.
     *
     * @param  string  $within  the name of the list the item is in, with a dot after it, or nothing for the form
     * @param  array<array-key, mixed>  $sent
     * @param  array<array-key, mixed>|null  $held  what was there before, or null for a new item
     * @param  bool  $fires  whether the hooks fire, or the answers are only set
     */
    protected function answer(Schema $schema, string $prefix, string $within, array $sent, ?array $held, bool $fires): void
    {
        $given = $fires ? $this->given[$prefix] ?? [] : [];
        $same = $stood = [];

        do {
            $before = count($given);
            $fields = self::answerable($schema, $prefix);

            $answers = array_diff_key(array_intersect_key($this->answers($fields, $sent, $within), $fields), $given);

            // With no hook to wait for, a list is last, so it need not be
            // looked into again for what is answered after it.
            if (! $fires) {
                $lists = array_filter($fields, fn (FormField $field): bool => $field instanceof Repeater || $field instanceof BlockList);
                $answers = array_diff_key($answers, $lists) + $answers;
            }

            foreach ($answers as $path => $value) {
                $path = (string) $path;
                $field = $fields[$path];
                $name = self::name($within, $path);
                $isActors = in_array($name, $this->actors, true);

                // The signed-in person is this package's own answer, set in
                // a Hidden field as well.
                if (! ($isActors && ! $fires) && (! self::isFillable($field) || (! $isActors && $this->bars($field, $name, $within, $value) !== null))) {
                    continue;
                }

                // An upload's id is never a field's value: a file field saves
                // any text it holds as the path of a file.
                if ($field instanceof BaseFileUpload && ! isset($this->files[$name])) {
                    continue;
                }

                $given[$path] = true;
                $was = self::at($held ?? [], $path);
                $isList = $field instanceof Repeater || $field instanceof BlockList;
                $value = $this->keyed($field, $isList ? $value : $this->withActors($field, $name, self::mapped($field, $value), self::mapped($field, $was)));

                // Not a list with a Hidden secret, which is refused by name in
                // an item, right or not.
                if ($held !== null && ! isset($this->guarded[$name]) && self::holds($held, $path) && $this->isSame($was, $value) && $this->isSame($field->getRawState(), $value)) {
                    $same[$path] = true;
                    $stood += $isList ? [] : [$path => $field->getRawState()];

                    continue;
                }

                // Nothing sent for a list there is nothing in. An item nobody
                // filled is one, but for the blank ones a new record starts with.
                if ($isList && ! is_array($value) && $this->isNothing($value) && ($this->recordless ? $this->isNothing($was) : Arr::wrap($was) === []) && ($held !== null || ! $this->isUntold($within))) {
                    // It stays empty, without the blank ones of a new item.
                    if ($was === []) {
                        $field->rawState([]);
                    }

                    $same[$path] = true;

                    continue;
                }

                if ($field instanceof Repeater || $field instanceof BlockList) {
                    try {
                        $this->answerItems($field, $name, $value, $held === null ? null : Arr::wrap($was), $fires);
                    } catch (ValidationException $why) {
                        // Told with the others that are refused, except where
                        // the next answer's hook would run first.
                        if ($fires) {
                            throw $why;
                        }

                        $this->misshapen[$prefix.$path] = $why->getMessage();
                    }
                } elseif ($field instanceof BaseFileUpload) {
                    // Added to the files a field of several held, which the
                    // agent is not shown, and in place of the one of any
                    // other. Each keeps its key: a media library field
                    // deletes the saved file whose key is not there.
                    $files = $field->isMultiple() ? Arr::wrap($was) : [];

                    foreach ($this->files[$name] as $file) {
                        $files[(string) Str::uuid()] = $file;
                    }

                    $field->rawState($files);
                } elseif (is_array($value)) {
                    $field->state($value);
                } else {
                    // As it was sent, for the form's own validation to judge.
                    $field->rawState($value);
                }

                if ($fires) {
                    $this->changed($field, $prefix.$path);
                }

                $stood += $isList || $field instanceof BaseFileUpload ? [] : [$path => $field->getRawState()];
            }

            // Built again for these answers, as each request of a browser
            // builds it, and asked again: an answer or its hook can bring
            // the field of another one into the form, or open it.
            if (count($given) > $before) {
                $schema->clearCachedChildSchemas();
            }

            $this->given[$prefix] = $fires ? $given : [];
        } while (count($given) > $before || ($fires && $this->isAskedAgain($schema, $prefix, $within, $given)));

        // An item is sent whole, so a later field's hook that writes over what
        // was sent for it would lose that without a word. It is given again,
        // as a person does who fills it in last.
        $fields = $fires && $within !== '' ? self::answerable($schema, $prefix) : [];

        foreach (array_intersect_key($stood, $fields) as $path => $state) {
            $field = $fields[$path] ?? null;

            if ($field !== null && self::isFillable($field) && $field->getRawState() !== $state) {
                $field->rawState($state);
                $this->changed($field, $prefix.$path);
                $schema->clearCachedChildSchemas();
                $fields = self::answerable($schema, $prefix);
            }
        }

        // The items a new record starts with are the person's as well, sent
        // as they are or not at all.
        foreach ($this->recordless ? array_diff_key(self::answerable($schema, $prefix), array_diff_key($given, $same)) : [] as $path => $list) {
            foreach ($list instanceof Repeater || $list instanceof BlockList ? $list->getItems() : [] as $item) {
                $this->answer($item, $item->getStatePath().'.', self::name($within, (string) $path).'.', [], null, $fires);
            }
        }
    }

    /**
     * Runs what listens for a change of a field, as a browser's request
     * does. Filament looks for the field through the whole form first, once
     * for each answer, so it is asked only where the field, or what it is
     * in, has a hook.
     */
    protected function changed(FormField $field, string $path): void
    {
        if (self::isListenedTo($field)) {
            $this->livewire->updatedInteractsWithSchemas($path);
        }
    }

    /** Whether a field, or what it is in, has a hook. */
    protected static function isListenedTo(FormField $field): bool
    {
        for ($node = $field; $node !== null; $node = $node->getContainer()->getParentComponent()) {
            if ((new ReflectionProperty($node, 'afterStateUpdated'))->getValue($node) !== []) {
                return true;
            }
        }

        return false;
    }

    /** Whether a list, what it is in, or a field of any of its items has a hook. */
    protected static function isAnyListenedTo(Repeater|BlockList $list): bool
    {
        foreach ($list->getItems() as $item) {
            foreach (self::answerable($item, '') as $field) {
                if ($field instanceof Repeater || $field instanceof BlockList ? self::isAnyListenedTo($field) : self::isListenedTo($field)) {
                    return true;
                }
            }
        }

        return self::isListenedTo($list);
    }

    /**
     * What was sent for one field that holds several values by name, with
     * whose the record is as it was, since the ones sent take the place of
     * them all, or with the signed-in person where a KeyValue makes one.
     */
    protected function withActors(FormField $field, string $name, mixed $value, mixed $was): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        foreach ($this->actorsIn($name) as $key) {
            if ($this->recordless) {
                $value = $field instanceof KeyValue && $this->actor !== null ? array_replace($value, [$key => $this->actor]) : $value;
            } elseif (is_array($was) && Arr::has($was, $key)) {
                Arr::set($value, $key, Arr::get($was, $key));
            }
        }

        return $value;
    }

    /** @return list<string> what a field holds under a name of its own that is filled from the signed-in person */
    protected function actorsIn(string $name): array
    {
        return array_values(array_map(
            fn (string $one): string => substr($one, strlen($name) + 1),
            array_filter($this->actors, fn (string $one): bool => str_starts_with($one, "{$name}.")),
        ));
    }

    /**
     * A list's items, each added as its button adds one, with the defaults
     * of the item's fields, and then answered field by field. The list is
     * replaced whole, since its items carry no key an agent could name.
     *
     * @param  array<array-key, mixed>|null  $held  the items that were there before, or null in an item that was not
     */
    protected function answerItems(Repeater|BlockList $list, string $name, mixed $value, ?array $held, bool $fires): void
    {
        $at = (string) $list->getStatePath();
        [$around, $state, $why] = $this->filled[$at] ?? [null, null, null];

        // Nothing changed since it was filled without the hooks.
        if (! $fires || $around === null || $state !== $list->getRawState() || $around !== $this->near($list)) {
            $why = $this->fill($list, $name, $value, $held);
            $this->filled[$at] = [$this->near($list), $list->getRawState(), $why];
        }

        if ($fires) {
            $this->fire($list, $name, $why, isFirst: true);
        }
    }

    /** @throws ValidationException */
    protected function refuse(Repeater|BlockList $list, string $name, string $why): never
    {
        // Nobody looks into it, so nobody knows what is in it.
        $this->masked[$name] = true;

        throw ValidationException::withMessages([(string) $list->getStatePath() => ["[{$list->getName()}] {$why}"]]);
    }

    /**
     * Fills a list with its items, each with its answers set and no hook run.
     *
     * @param  array<array-key, mixed>|null  $held
     * @return string|null why the panel would not let a person make this list of the one there was, which is said once every answer is in, since one of them can decide it
     *
     * @throws ValidationException
     */
    protected function fill(Repeater|BlockList $list, string $name, mixed $value, ?array $held): ?string
    {
        $refuse = fn (string $why): never => $this->refuse($list, $name, $why);

        // Rows of the database: replacing them would delete each one, with
        // its key and what the form does not show of it, and make another.
        if ($list instanceof Repeater && $list->hasRelationship() && $list->getCachedExistingRecords()->isNotEmpty()) {
            $refuse("lists saved records, which carry no key here, so a list sent would delete them and make new ones; leave [{$list->getName()}] out.");
        }

        $shape = $list instanceof BlockList ? 'takes a list of blocks, each an object with its type and its data' : 'takes a list of objects, each keyed by field';

        // Nothing at all is no list, and would drop every item by the way.
        if (! is_array($value) || ! array_is_list($value)) {
            $refuse("{$shape}; send [] to take every item out, or leave it out.");
        }

        $items = [];
        $answers = [];

        foreach ($value as $item) {
            $answer = $list instanceof BlockList && is_array($item) ? $item['data'] ?? [] : $item;

            if (! is_array($item) || ! is_array($answer) || ($list instanceof BlockList && ! is_string($item['type'] ?? null))) {
                $refuse("{$shape}.");
            }

            // Filament would save what is beside them as it is.
            $beside = $list instanceof BlockList ? array_keys(array_diff_key($item, ['type' => true, 'data' => true])) : [];

            if ($beside !== []) {
                $refuse('takes blocks of a type and its data, and nothing beside them: leave ['.implode(', ', $beside).'] out.');
            }

            $key = $list->generateUuid() ?? count($items);
            $items[$key] = $list instanceof BlockList ? ['type' => $item['type'], 'data' => []] : [];
            $answers[$key] = $answer;
        }

        $saved = $this->saved($list, $name, $held ?? []);
        $allowed = $held === null ? null : $this->allowed($list, $saved, $items, $answers);
        $list->rawState($items);
        $schemas = $list->getItems();

        if ($list instanceof BlockList && array_diff_key($items, $schemas) !== []) {
            $refuse('offers the blocks: '.implode(', ', array_map(fn (Block $block): string => $block->getName(), $list->getBlocks())).'.');
        }

        $whys = [];

        // The picker stops offering a block there is the most of, and nothing
        // else asks.
        foreach ($list instanceof BlockList ? $list->getBlocks() : [] as $block) {
            $count = fn (array $of): int => count(array_filter($of, fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === $block->getName()));
            $most = $block->getMaxItems();

            if ($most !== null && $count($items) > max($most, $count($held ?? []))) {
                $whys[] = "takes no more than {$most} of the block [{$block->getName()}].";
            }
        }

        $this->items[(string) $list->getStatePath()] = [];
        $kinds = $this->kinds($saved);
        // As many as there were, where none can go, are the same ones.
        $isEach = $allowed !== null && (! $allowed['add'] || (! $allowed['delete'] && count($items) === count($saved)));
        $asked = [];
        $ask = function (int|string $key, ?int $place) use ($list, $schemas, $name, $answers, $saved, &$asked): array {
            return $asked[$key][$place ?? 'new'] ??= $this->asked($list, $schemas[$key], $key, $name, $answers[$key], $place === null ? null : $saved[$place]);
        };
        $isLocking = function (int|string $key, int $place) use ($list, $schemas, $name, $saved): bool {
            [$is, $new] = array_map(fn (?FilamentItem $as): array => $this->asked($list, $schemas[$key], $key, $name, $saved[$place]->data, $as)['closed'], [$saved[$place], null]);

            return array_diff($is, $new) !== [] || array_diff($new, $is) !== [];
        };
        // Whether a guess at what no agent is told is right is told by nothing.
        $told = array_map(fn (array $answer): array => $this->unbarred([$name], $answer), $answers);
        // A new record's items are the form's own, and nobody's to lose.
        $isKept = $held !== null && ! $this->recordless;
        $untold = &$this->untold[$name][(string) $list->getStatePath()];
        $untold = $isKept && $saved !== [];
        $matched = $this->matched($ask, $items, $told, $saved, $kinds, $isEach, $isEach && ! $allowed['move'] && count($items) === count($saved), $isLocking);
        $whys[] = $isKept ? $this->lost($ask, $name, $saved, $items, $told, $matched, $isEach) : null;
        $matched = $isEach ? $this->paired($ask, $items, $saved, $matched) : $matched;

        // Nobody moved one where the list has no button for it: they typed in
        // it what the other had, and the hooks heard of it. Nor did a new one
        // come before it, since a button adds one last, and deleting one only
        // brings the others up.
        if ($allowed !== null && ! $allowed['move']) {
            $heres = array_flip(array_keys($items));
            $isPassed = fn (int $place, int|string $key): bool => $heres[$key] > $place || array_filter($matched, fn (int $other, int|string $of): bool => ($heres[$of] <=> $heres[$key]) !== ($other <=> $place), ARRAY_FILTER_USE_BOTH) !== [];
            $matched = array_filter($matched, fn (int $place, int|string $key): bool => $this->losses($saved[$place], []) !== [] || ! $isPassed($place, $key), ARRAY_FILTER_USE_BOTH);
        }

        $heres = [];

        // One in the place of one that has nothing to lose is that one, if
        // the form takes it so: only the hooks of what is changed run then.
        foreach (array_keys($schemas) as $place => $key) {
            $here = isset($matched[$key]) || in_array($place, $matched, true) ? null : $saved[$place] ?? null;
            $heres += $here !== null && $here->type === ($items[$key]['type'] ?? null) && $this->losses($here, []) === []
                && $this->stage($list, $schemas[$key], $key, $name, $answers[$key], $here) === [] ? [$key => $place] : [];
        }

        $untold = $isKept && array_diff(array_keys($saved), $matched, $heres) !== [];

        foreach (array_keys($schemas) as $place => $key) {
            $one = isset($matched[$key]) ? $saved[$matched[$key]] : null;

            if (! isset($heres[$key])) {
                $this->stage($list, $schemas[$key], $key, $name, $answers[$key], $one);
            }

            // One that was closed keeps what it had.
            foreach ($isKept && $one !== null ? array_diff_key($one->lists, $one->closed) : [] as $path => $those) {
                $losses = self::holds($answers[$key], $path) ? [] : array_unique(array_merge(...array_map(fn (FilamentItem $inner): array => $this->losses($inner, []), $those)));
                $field = $losses === [] ? null : self::answerable($schemas[$key], $schemas[$key]->getStatePath().'.')[$path] ?? null;

                if ($field !== null && self::isFillable($field)) {
                    $whys[] = 'has an item '.($place + 1)." with a list [{$path}] whose items have values no agent fills, which would be lost where that list is left out: send [{$path}] as it was read, or [] to take every item out of it.";
                }
            }
        }

        $whys[] = $allowed === null ? null : $this->disallowed($allowed, $saved, $kinds, $items, $matched);

        return array_values(array_filter($whys))[0] ?? null;
    }

    /**
     * Gives the items of a list their answers with the hooks, or those a
     * later hook has opened since, one of another item's included. A field a
     * hook closes that was sent nothing keeps what the item had, as it does
     * where an answer closes it, unless a hook wrote something else there.
     *
     * An item whose answers are all in is not given them again where no hook
     * would hear of it.
     *
     * @param  string|null  $why  why the list is refused, before any hook of its items runs
     * @param  bool  $isFirst  whether nothing changed since it was filled
     *
     * @throws ValidationException
     */
    protected function fire(Repeater|BlockList $list, string $name, ?string $why = null, bool $isFirst = false): void
    {
        if ($why !== null) {
            $this->refuse($list, $name, $why);
        }

        $at = (string) $list->getStatePath();
        $this->around[$at] = $this->around($at);
        $isQuiet = $isFirst && ! self::isAnyListenedTo($list);

        foreach (array_intersect_key($list->getItems(), $this->items[$at]) as $key => $schema) {
            $item = $this->items[$at][$key];
            $prefix = $schema->getStatePath().'.';

            if ($isQuiet && $item['taken']) {
                $fields = self::answerable($schema, $prefix);
                $this->given[$prefix] = array_fill_keys(array_keys($this->sent($fields, $item['sent'])), true);

                foreach (array_intersect_key($fields, $this->given[$prefix]) as $path => $inner) {
                    if (($inner instanceof Repeater || $inner instanceof BlockList) && isset($this->filled[$prefix.$path])) {
                        $this->fire($inner, self::name("{$name}.", (string) $path), $this->filled[$prefix.$path][2], isFirst: true);
                    }
                }
            } else {
                $this->answer($schema, $prefix, "{$name}.", $item['sent'], $item['had'], true);
            }

            foreach (array_diff_key($this->closed($schema), $this->given[$prefix]) as $path => $field) {
                if (self::holds($item['had'] ?? [], (string) $path) && $field->getRawState() === self::at($item['set'], (string) $path)) {
                    $field->rawState(self::at($item['had'] ?? [], (string) $path));
                }
            }
        }
    }

    /**
     * Whether a hook changed the form around a list since its items were
     * answered, which can open a field of theirs or close one, so that they
     * were asked again.
     *
     * @param  array<array-key, true>  $given
     */
    protected function isAskedAgain(Schema $schema, string $prefix, string $within, array $given): bool
    {
        $isAny = false;

        foreach (array_intersect_key(self::answerable($schema, $prefix), $given) as $path => $list) {
            $at = $prefix.$path;

            if (($list instanceof Repeater || $list instanceof BlockList) && isset($this->around[$at]) && $this->around[$at] !== $this->around($at)) {
                $this->fire($list, self::name($within, (string) $path));
                $isAny = true;
            }
        }

        return $isAny;
    }

    /**
     * What the form holds around a list, and around each list it is in, but
     * not the other items of those: they are filled one after the other, and
     * what one of them closes in another is still refused at the end.
     *
     * @return list<array<array-key, mixed>>
     */
    protected function near(Repeater|BlockList $list): array
    {
        $at = (string) $list->getStatePath();

        for ($item = $list->getContainer(); ($parent = $item->getParentComponent()) !== null; $item = $parent->getContainer()) {
            if ($parent instanceof Repeater || $parent instanceof BlockList) {
                $state = self::values($item);
                Arr::forget($state, substr($at, strlen("{$item->getStatePath()}.")));

                return [$state, ...$this->near($parent)];
            }
        }

        return [$this->around($at)];
    }

    /** @return array<array-key, mixed> what the form holds but for what is at a state path */
    protected function around(string $at): array
    {
        $state = self::values($this->schema);
        Arr::forget($state, substr($at, strlen($this->prefix)));

        return $state;
    }

    /**
     * Which buttons the list gives a person, once every answer is in, since
     * one of them can decide it. A button can be asked of the items as well,
     * and a person fills them in before pressing it or after. So it is asked
     * of them as they were, with nothing but what no agent fills, and as they
     * are sent, and is given where one of these gives it.
     *
     * How many there are is as when it is pressed: one less than are sent to
     * add the last, and one more to delete it. The first that is deleted is
     * so while all that were there still are.
     *
     * @param  list<FilamentItem>  $saved
     * @param  array<array-key, array<array-key, mixed>>  $items  the items sent, each with its block's type
     * @param  array<array-key, array<array-key, mixed>>  $answers  what was sent for the fields of each
     * @return array{add: bool, delete: bool, move: bool}
     */
    protected function allowed(Repeater|BlockList $list, array $saved, array $items, array $answers): array
    {
        [$was, $now] = [count($saved), count($items)];
        [$types, $sent] = [array_values(array_map(fn (array $item): mixed => $item['type'] ?? null, $items)), array_values($answers)];
        $row = fn (mixed $type, array $data): array => $list instanceof BlockList ? ['type' => $type, 'data' => $data] : $data;
        $states = [[], [], []];

        for ($place = 0; $place < max($was, $now + 1); $place++) {
            $one = $was === 0 ? null : $saved[$place % $was];
            $closed = [];

            foreach ($one->closed ?? [] as $path => $value) {
                $closed = self::put($closed, self::steps((string) $path), $value);
            }

            $states[0][] = $row($one?->type, $one->data ?? []);
            $states[1][] = $row($one?->type, $closed);
            $states[2][] = $now === 0 ? $states[1][$place] : $row($types[$place % $now], array_replace_recursive($sent[$place % $now], $place < $was ? $closed : []));
        }

        $gives = function (int $count, string $button) use ($list, $states): bool {
            foreach ($states as $rows) {
                $list->rawState(array_slice($rows, 0, $count));

                if (match ($button) {
                    'add' => $list->isAddable(),
                    'delete' => $list->isDeletable(),
                    default => $list->isReorderable(),
                }) {
                    return true;
                }
            }

            return false;
        };

        return [
            'add' => $gives(max($now - 1, 0), 'add'),
            'delete' => $gives($now + 1, 'delete') && $gives(max($was, $now + 1), 'delete'),
            'move' => $gives(max($was, $now), 'move'),
        ];
    }

    /**
     * The items a list had, by their place. What no agent fills is asked of
     * each as it was, since one closed value can open the field of another,
     * and is all that is lost with an item nobody can tell: the rest is in
     * what was sent.
     *
     * @param  array<array-key, mixed>  $held
     * @return list<FilamentItem>
     */
    protected function saved(Repeater|BlockList $list, string $name, array $held): array
    {
        // Before the lists in its items, which it can start with as well. A
        // copy, since a Repeater asked for its default takes it for its state.
        if ($this->isStarted) {
            $this->defaults[(string) $list->getStatePath()] ??= Arr::flatten(Arr::wrap((clone $list)->getDefaultState()));
        }

        $schemas = $list->rawState($held)->getItems();
        $parts = $blanks = $again = [];

        foreach ($held as $key => $one) {
            $type = $list instanceof BlockList && is_array($one) && is_string($one['type'] ?? null) ? $one['type'] : null;
            $data = $list instanceof BlockList && is_array($one) ? $one['data'] ?? [] : $one;
            // None for a block the form no longer has.
            $fields = isset($schemas[$key]) ? self::answerable($schemas[$key], $schemas[$key]->getStatePath().'.') : [];
            $closed = array_filter($fields, self::isClosed(...));
            $open = array_filter(array_diff_key($fields, $closed), self::isFillable(...));
            $paths = array_map(strval(...), array_keys($closed));
            // And what an answer outside the list has opened since, and what
            // the form has no field for, which a person's save keeps as well.
            $bare = is_array($data) ? array_map(strval(...), array_keys(array_diff_key($this->opened($fields, $data, isSaved: true), $fields))) : [];
            $paths = isset($schemas[$key]) ? array_values(array_unique([...$paths, ...$this->shut["{$name}.{$key}"] ?? [], ...$bare])) : [];
            $lists = [];

            foreach ($closed + $open as $path => $field) {
                $items = $field instanceof Repeater || $field instanceof BlockList ? Arr::wrap($field->getRawState()) : [];
                $lists += $items === [] ? [] : [$path => $this->saved($field, self::name("{$name}.", (string) $path), $items)];
            }

            $parts[$key] = [$type, is_array($data) ? $data : [], $closed + $open, $paths, $lists];
        }

        foreach (array_intersect_key($parts, $schemas) as $key => [$type]) {
            $blanks[$type ?? ''] ??= self::blank($schemas[$key]);
            $again[$type ?? ''] ??= self::blank($schemas[$key]);
        }

        $list->rawState($held);

        return array_map(function (array $part) use ($name, $blanks, $again): FilamentItem {
            [$type, $data, $fields, $paths, $lists] = $part;
            $blank = $blanks[$type ?? ''] ?? [];
            $closed = array_map(fn (string $path): mixed => self::at($data, $path), array_combine($paths, $paths));

            foreach (array_filter(array_diff_key($closed, $fields), $this->isNothing(...)) as $path => $was) {
                // What no agent answers is never in a new one.
                if ($this->barsName($at = self::name("{$name}.", (string) $path)) === null && ! $this->isUnshown(null, $at)) {
                    $this->empties[$name][$type ?? ''][(string) $path] = true;
                }
            }

            $own = array_filter($closed, fn (mixed $value, string|int $path): bool => ! $this->isLike($default = self::at($blank, (string) $path), $value)
                && ($this->isSame($default, self::at($again[$type ?? ''] ?? [], (string) $path)) || $this->wasThere($value)), ARRAY_FILTER_USE_BOTH);

            return new FilamentItem($type, $data, $fields, $closed, $own, $blank, $lists);
        }, array_values($parts));
    }

    /**
     * Whether a value the form makes up anew for each new item, such as a
     * key, was there before the form: it is a record's, or what the list was
     * told to start with. What the form has just made up is nobody's to lose,
     * and neither is the key of an item saved before its list had one.
     */
    protected function wasThere(mixed $value): bool
    {
        return $this->isStarted
            ? array_filter(Arr::flatten($this->defaults, 1), fn (mixed $given): bool => $this->isSame($given, $value)) !== []
            : ! $this->isNothing($value);
    }

    protected function isLike(mixed $one, mixed $other): bool
    {
        return ($this->isNothing($one) && $this->isNothing($other)) || $this->isSame($one, $other);
    }

    /**
     * The first item like each one, by their places: with the same of its
     * own, and in the lists it holds. One is as good as the other, whatever a
     * person typed in them.
     *
     * @param  list<FilamentItem>  $saved
     * @return list<int>
     */
    protected function kinds(array $saved): array
    {
        $kinds = [];

        foreach ($saved as $place => $one) {
            $like = array_filter(array_unique($kinds), fn (int $other): bool => $this->isAlike($saved[$other], $one));
            $kinds[] = $like === [] ? $place : reset($like);
        }

        return $kinds;
    }

    protected function isAlike(FilamentItem $one, FilamentItem $other): bool
    {
        [$lists, $others] = array_map(fn (FilamentItem $item): array => array_filter(array_map(
            fn (array $items): array => array_values(array_filter($items, fn (FilamentItem $inner): bool => $this->losses($inner, []) !== [])),
            $item->lists,
        )), [$one, $other]);

        if ($one->type !== $other->type || array_keys($one->own) !== array_keys($other->own) || ! $this->isSame($one->own, $other->own) || array_keys($lists) !== array_keys($others)) {
            return false;
        }

        foreach ($lists as $path => $items) {
            if (count($items) !== count($others[$path]) || array_filter($items, fn (FilamentItem $inner, int $at): bool => ! $this->isAlike($inner, $others[$path][$at]), ARRAY_FILTER_USE_BOTH) !== []) {
                return false;
            }
        }

        return true;
    }

    /**
     * What an item had of its own that an item sent says nothing of, by name,
     * and would lose if it were not known as that one. Another value sent
     * says nothing where a new item would take it without a word, such as
     * null for a key.
     *
     * Each item sent for a list in it says so for one of those there. Where
     * all sent do, or none is sent, the others go because the agent says so.
     *
     * @param  array<array-key, mixed>  $answers
     * @param  (Closure(string): bool)|null  $isDropped  whether another value sent for a path says nothing of what was there
     * @return list<string>
     */
    protected function losses(FilamentItem $one, array $answers, ?Closure $isDropped = null): array
    {
        $losses = array_filter(array_map(strval(...), array_keys($one->own)), fn (string $path): bool => ! self::holds($answers, $path)
            || (! $this->isHeld($one->fields[$path] ?? null, $one->own[$path], self::at($answers, $path))
                && ($isDropped === null || $isDropped($path) || (! isset($one->fields[$path]) && is_array($sent = self::at($answers, $path)) && Arr::flatten($sent) === []))));

        foreach (array_diff_key($one->lists, array_flip($losses)) as $path => $items) {
            $sent = self::at($answers, $path);
            $rows = is_array($sent) ? $this->rows($one->fields[$path] ?? null, $sent) : [];
            $lost = fn (FilamentItem $item, array $row, int $at): array => $this->losses($item, $row, $isDropped === null ? null : fn (string $inner): bool => $isDropped("{$path}.{$at}.{$inner}"));
            $counts = array_filter(array_map(fn (FilamentItem $item): int => count($this->losses($item, [])), $items));
            $gone = [];
            // Those with the most of their own first, since fewer say it.
            arsort($counts);

            foreach (array_keys($counts) as $place) {
                $item = $items[$place];
                $told = array_filter($rows, fn (array $row, int $at): bool => $row[0] === $item->type && $lost($item, $row[1], $at) === [], ARRAY_FILTER_USE_BOTH);

                if ($told === []) {
                    $gone[] = $item;
                } else {
                    unset($rows[isset($told[$place]) ? $place : array_key_first($told)]);
                }
            }

            foreach ($gone as $item) {
                foreach (is_array($sent) ? $rows : [[$item->type, []]] as $at => [$type, $row]) {
                    $losses = [...$losses, ...array_map(fn (string $inner): string => "{$path}.{$inner}", $type === $item->type ? $lost($item, $row, $at) : [])];
                }
            }
        }

        return array_values(array_unique($losses));
    }

    /**
     * The items sent for a list, each with its block's type and by field, as
     * the list would hold them.
     *
     * @return list<array{string|null, array<array-key, mixed>}>
     */
    protected function rows(?FormField $list, mixed $value): array
    {
        return array_values(array_map(function (mixed $row) use ($list): array {
            $type = $list instanceof BlockList && is_array($row) ? $row['type'] ?? null : null;
            $data = $list instanceof BlockList && is_array($row) ? $row['data'] ?? [] : $row;

            return [is_string($type) ? $type : null, is_array($data) ? $data : []];
        }, is_array($value) && $list !== null ? Arr::wrap($this->keyed($list, $value)) : []));
    }

    /**
     * Whether an item sent is a saved one as it was read: each answer as it
     * was, and none left out but what no agent fills.
     *
     * @param  array<array-key, mixed>  $answers
     * @param  bool  $isRest  whether its lists may have fewer items, or those in another order, each as it was read: one at the least, or nothing says it is that one
     */
    protected function isAsRead(FilamentItem $one, array $answers, bool $isRest = false): bool
    {
        $isLeft = ! $isRest || $one->lists === [];

        foreach (array_diff_key($this->opened($one->fields, $answers), $one->fields) as $path => $value) {
            // Nothing for a field the form does not show says nothing.
            if (! $this->isSame(self::at($one->data, (string) $path), $value) && (! $this->isNothing($value) || array_key_exists($path, $one->closed))) {
                return false;
            }
        }

        foreach ($one->fields as $path => $field) {
            $path = (string) $path;

            if (isset($one->lists[$path]) && (self::holds($answers, $path) || ! array_key_exists($path, $one->closed))) {
                $rows = $this->rows($field, self::at($answers, $path));

                if ($isRest ? ! self::holds($answers, $path) : count($rows) !== count($one->lists[$path])) {
                    return false;
                }

                $isLeft = $isLeft || $rows !== [];
                $left = $one->lists[$path];

                foreach ($rows as $at => [$type, $row]) {
                    $as = array_filter($isRest ? $left : array_intersect_key($left, [$at => true]), fn (FilamentItem $item): bool => $item->type === $type && $this->isAsRead($item, $row, $isRest));

                    if ($as === []) {
                        return false;
                    }

                    unset($left[array_key_first($as)]);
                }

                continue;
            }

            $held = self::at($one->data, $path);
            $sent = self::at($answers, $path);

            // Nothing sent for a list there is nothing in is what it was.
            if (self::holds($answers, $path) ? ! $this->isHeld($field, $held, $sent) && ($held !== [] || ! $this->isNothing($sent)) : ! array_key_exists($path, $one->closed) && ! $this->isNothing($held)) {
                return false;
            }
        }

        return $isLeft;
    }

    /**
     * Whether an item sent can be a saved one, by what of it no agent fills:
     * told, where it is sent with some of it that a new one could not have,
     * and wrong, where some is sent otherwise. Null where that is Hidden,
     * since no answer opens it: it is another item then. A value a person
     * could have typed says neither.
     *
     * @param  array<array-key, mixed>  $answers
     * @param  Closure(string): bool  $isRefused  whether a new item is refused for what was sent at a path
     * @param  Closure(string): bool  $isShut  whether nobody fills what is at a path, for all the answers
     * @return array{told: bool, wrong: bool}|null
     */
    protected function fit(FilamentItem $one, array $answers, Closure $isRefused, Closure $isShut): ?array
    {
        $told = $wrong = false;
        // Refused in any new item, whatever the answers are.
        $isSign = fn (FilamentItem $item, string $path, mixed $sent): bool => ($item->fields[$path] ?? null) instanceof Hidden && ! $this->isSame(self::at($item->blank, $path), $sent);

        // Hidden ones first: where one is another's, the form need not be asked.
        foreach ([...array_keys(array_filter($one->closed, fn (string $path): bool => ($one->fields[$path] ?? null) instanceof Hidden, ARRAY_FILTER_USE_KEY)), ...array_keys($one->closed)] as $path) {
            $path = (string) $path;
            $value = $one->closed[$path];
            $sent = self::at($answers, $path);
            $field = $one->fields[$path] ?? null;

            if (! self::holds($answers, $path)) {
                continue;
            }

            if ($this->isHeld($field, $value, $sent)) {
                $told = $told || $isSign($one, $path, $sent) || ($isRefused($path) && ($field === null || $isShut($path)));
            } elseif ($field instanceof Hidden) {
                return null;
            } else {
                $wrong = $wrong || $isShut($path);
            }
        }

        foreach ($one->lists as $path => $items) {
            foreach ($this->rows($one->fields[$path] ?? null, self::at($answers, $path)) as $place => [$type, $row]) {
                $items = array_filter($one->lists[$path], fn (FilamentItem $item): bool => $item->type === $type);
                $fits = array_filter(array_map(fn (FilamentItem $item): ?array => $this->fit(
                    $item,
                    $row,
                    fn (string $inner): bool => $isRefused("{$path}.{$place}.{$inner}"),
                    fn (string $inner): bool => $isShut("{$path}.{$place}.{$inner}"),
                ), $items));

                // One of another item's list, or else a new one.
                if ($fits === [] && array_filter($items, fn (FilamentItem $item): bool => array_filter(array_keys($item->closed), fn (int|string $at): bool => self::holds($row, (string) $at) && $isSign($item, (string) $at, self::at($row, (string) $at))) !== []) !== []) {
                    return null;
                }

                $told = $told || array_filter($fits, fn (array $fit): bool => $fit['told']) !== [];
                $wrong = $wrong || ($fits !== [] && array_filter($fits, fn (array $fit): bool => ! $fit['wrong']) === []);
            }
        }

        return ['told' => $told, 'wrong' => $wrong];
    }

    /**
     * Which saved item each one sent is, by its key and that one's place, and
     * none for a new one. What no agent fills, such as the key an item is
     * saved under or a price the form works out, belongs to its own item: one
     * that is taken for another moves it there, and one that is taken for new
     * loses it. So nothing is guessed. An item sent is a saved one only
     *
     * - by what it says that no new one could, where that is one kind's alone,
     * - as it was read, though that is left out, or
     * - because the list's buttons leave nothing else it could be.
     *
     * Two that could be the same one are neither, unless they say all of what
     * is its own.
     *
     * @param  Closure(int|string, int|null): array{refused: list<string>, closed: list<string>}  $ask  how the form takes an item sent, as the saved one in a place or as a new one
     * @param  array<array-key, array<array-key, mixed>>  $items  the items sent, each with its block's type
     * @param  array<array-key, array<array-key, mixed>>  $answers  what was sent for the fields of each
     * @param  list<FilamentItem>  $saved
     * @param  list<int>  $kinds
     * @param  bool  $isEach  whether each is one that was there, since none could be added, or none was
     * @param  bool  $isPinned  whether each is the one in its place, since none could be moved either
     * @param  Closure(int|string, int): bool  $isLocking  whether what no agent fills of the saved one in a place opens or closes a field of it, asked where an item sent is
     * @return array<array-key, int>
     */
    protected function matched(Closure $ask, array $items, array $answers, array $saved, array $kinds, bool $isEach, bool $isPinned, Closure $isLocking): array
    {
        $could = $read = $rest = $matched = $torn = [];
        $heres = array_flip(array_keys($items));
        $losses = fn (int|string $key, int $place): array => $this->losses($saved[$place], $answers[$key], self::isDropped($ask, $key, $place));
        // Whether what one that was there has closed decides what else of it
        // is. Asking each item sent of each saved one takes long, and only
        // then does a new one not answer for them all.
        $shut = fn (int|string $key, ?int $place): array => [...$ask($key, $place)['closed'], ...$ask($key, $place)['refused']];
        $isLocked = function () use (&$locked, $items, $saved, $shut, $isLocking): bool {
            if ($locked !== null) {
                return $locked;
            }

            // One of each way the answers of an item close its fields.
            $ways = [];

            foreach ($items as $key => $item) {
                $ways[is_string($item['type'] ?? null) ? $item['type'] : ''][implode(' ', $shut($key, null))] ??= $key;
            }

            return $locked = array_filter($saved, function (FilamentItem $one, int $place) use ($items, $shut, $isLocking, $ways): bool {
                // What any new one has locks nothing more in this one.
                if (array_filter($one->closed, fn (mixed $was, int|string $path): bool => ! $this->isLike(self::at($one->blank, (string) $path), $was), ARRAY_FILTER_USE_BOTH) === []) {
                    return false;
                }

                // By the one in its place, by any other that could be it, and
                // by what it held, where the answers of those hide it.
                $here = array_keys(array_filter(array_slice($items, $place, 1, true), fn (array $item): bool => ($item['type'] ?? null) === $one->type));
                $keys = array_unique([...$here, ...array_values($ways[$one->type ?? ''] ?? [])]);

                return array_filter($keys, fn (int|string $key): bool => array_diff($shut($key, $place), $shut($key, null)) !== [] || array_diff($shut($key, null), $shut($key, $place)) !== []) !== []
                    || ($keys !== [] && $isLocking($keys[0], $place));
            }, ARRAY_FILTER_USE_BOTH) !== [];
        };

        foreach ($heres as $key => $here) {
            $isRefused = fn (string $path): bool => $isEach || self::isAt($ask($key, null)['refused'], $path);

            foreach (array_filter($saved, fn (FilamentItem $one): bool => $one->type === ($items[$key]['type'] ?? null)) as $place => $one) {
                $isShut = fn (string $path): bool => self::isShut($ask, $key, $place === $here || $isLocked() ? $place : null)($path);
                $fit = $this->fit($one, $answers[$key], $isRefused, $isShut);

                if ($fit !== null && ($isEach || $fit['told'])) {
                    $could[$key][$place] = ($fit['told'] ? 0 : 1) + ($fit['wrong'] ? 2 : 0);
                }

                if ($this->isAsRead($one, $answers[$key])) {
                    $read[$key][] = $place;
                } elseif ($one->own === [] && $this->isAsRead($one, $answers[$key], isRest: true)) {
                    $rest[$key][] = $place;
                }
            }

            // Unless it is another one, which nobody could have moved there.
            // A person can type what another had where an answer opens it.
            if ($isPinned && isset($could[$key][$here])) {
                $isOther = isset($read[$key])
                    ? ! in_array($kinds[$here], array_intersect_key($kinds, array_flip($read[$key])), true)
                    : $could[$key][$here] > 1 && min($could[$key]) === 0;
                $isMoved = $isOther && ((isset($read[$key]) && $losses($key, $here) !== []) || $ask($key, $here)['refused'] !== []);
                $matched += $isMoved ? [] : [$key => $here];
            }
        }

        do {
            $before = [count($matched), count($torn)];

            foreach (['told', 'read', 'left'] as $by) {
                // What is certain by now leaves less for the others.
                if (count($matched) > $before[0]) {
                    break;
                }

                if ($by === 'read') {
                    foreach (array_diff_key($read, $matched) as $places) {
                        $places = array_diff($places, $matched, $torn);
                        $same = array_keys(array_filter(array_diff_key($read, $matched), fn (array $those): bool => array_diff($those, $matched, $torn) === $places));

                        // Nobody can tell which of two that read the same is gone.
                        if (count($same) >= count($places) || count(array_unique(array_intersect_key($kinds, array_flip($places)))) === 1) {
                            $matched = $this->given($same, $places, $heres, $read, $matched);
                        }
                    }

                    continue;
                }

                $claims = [];

                foreach (array_diff_key($could, $matched) as $key => $ranks) {
                    $ranks = array_diff_key($ranks, array_flip($matched), array_flip($torn));
                    $best = $ranks === [] ? -1 : min($ranks);
                    $of = array_values(array_unique(array_intersect_key($kinds, array_flip(array_keys($ranks, $best, true)))));

                    if (count($of) === 1 && ($best % 2 === 0) === ($by === 'told')) {
                        $claims[$of[0]][] = $key;
                    }
                }

                foreach ($claims as $kind => $keys) {
                    $places = array_diff(array_keys($kinds, $kind, true), $matched);
                    $rivals = array_filter(array_diff_key($read, $matched, array_flip($keys)), fn (array $those): bool => array_intersect($those, $places) !== []);

                    // More of them than there are: only one that says all that
                    // is its own is still it for certain.
                    if (count($keys) + count($rivals) > count($places)) {
                        $keys = $by === 'told' ? array_filter($keys, fn (int|string $key): bool => $losses($key, $kind) === []) : [];
                        $torn = $keys === [] ? [...$torn, ...$places] : $torn;
                    }

                    $matched = $this->given($keys, $places, $heres, $read, $matched);
                }
            }
        } while ([count($matched), count($torn)] !== $before);

        // One that says all of what is its own loses nothing whichever it is,
        // so it is the one in its place, or else any that it could be.
        foreach ([[0, true], [0, false], [2, true], [2, false]] as [$rank, $isHere]) {
            foreach (array_diff_key($could, $matched) as $key => $ranks) {
                $matched = $this->given([$key], array_filter(
                    array_keys($ranks, $rank, true),
                    fn (int $place): bool => (! $isHere || $place === $heres[$key]) && $losses($key, $place) === [],
                ), $heres, $read, $matched);
            }
        }

        // One that is all in its lists is still that one with fewer of them,
        // where it is no other, and nothing else that was sent could be.
        $fewer = $matched;

        foreach (array_diff_key($rest, $matched) as $key => $places) {
            $places = array_values(array_diff($places, $fewer, $torn));
            $fewer += count($places) === 1 ? [$key => $places[0]] : [];
        }

        return count($fewer) === count($items) ? $fewer : $matched;
    }

    /**
     * Gives each of these items one of these places, those of what it reads
     * as first, and its own before another.
     *
     * @param  array<int|string>  $keys
     * @param  array<int>  $places
     * @param  array<array-key, int>  $heres  the place of each item sent
     * @param  array<array-key, list<int>>  $read
     * @param  array<array-key, int>  $matched
     * @return array<array-key, int>
     */
    protected function given(array $keys, array $places, array $heres, array $read, array $matched): array
    {
        foreach ([[true, true], [true, false], [false, true], [false, false]] as [$isRead, $isHere]) {
            foreach (array_diff($keys, array_keys($matched)) as $key) {
                $free = array_diff($isRead ? array_intersect($places, $read[$key] ?? []) : $places, $matched);
                $free = $isHere ? array_intersect($free, [$heres[$key]]) : $free;
                $matched += $free === [] ? [] : [$key => min($free)];
            }
        }

        return $matched;
    }

    /**
     * Why the items sent would lose what no agent fills of one that was
     * there, or null when nothing is lost without a word: one that is gone
     * while another is new is one nobody could tell.
     *
     * @param  Closure(int|string, int|null): array{refused: list<string>, closed: list<string>}  $ask
     * @param  list<FilamentItem>  $saved
     * @param  array<array-key, array<array-key, mixed>>  $items  the items sent, each with its block's type
     * @param  array<array-key, array<array-key, mixed>>  $answers
     * @param  array<array-key, int>  $matched
     */
    protected function lost(Closure $ask, string $name, array $saved, array $items, array $answers, array $matched, bool $isEach): ?string
    {
        $gone = array_diff_key($saved, array_flip($matched));

        foreach (array_keys($items) as $place => $key) {
            $losses = isset($matched[$key]) ? [] : array_merge(...array_map(
                fn (FilamentItem $one, int $at): array => $one->type === ($items[$key]['type'] ?? null) ? $this->losses($one, $answers[$key], self::isDropped($ask, $key, $at)) : [],
                $gone,
                array_keys($gone),
            ));

            if ($losses !== []) {
                $paths = array_filter(array_unique($losses), fn (string $path): bool => $this->barsName($at = self::name("{$name}.", $path)) === null && ! $this->isUnshown($saved[0]->fields[$path] ?? null, $at));
                // Nobody can send back what was shown in part.
                $parts = array_filter($paths, fn (string $path): bool => array_filter($gone, fn (FilamentItem $one): bool => $this->isBarredIn(self::name("{$name}.", $path), $one->own[$path] ?? null)) !== []);
                [$names, $parts] = array_map(fn (array $of): string => $of === [] ? '' : ' ['.implode(', ', array_map(self::plain(...), $of)).']', [$paths, $parts]);

                return "has items with values no agent fills{$names}, and nothing says which of them item ".($place + 1).' is, so those would be lost: send each item that is there as it was read, with these values and your changes to the others'
                    .($parts === '' ? '' : ", but leave{$parts} out, which no tool shows whole").($isEach ? '.' : ', and add an item or take one out in a call of its own.');
            }
        }

        return null;
    }

    /**
     * The rest of the items sent, where each is one that was there: nobody
     * can tell which, and nothing of any of them is left out, so each is one
     * the form takes it as, in their order.
     *
     * @param  Closure(int|string, int|null): array{refused: list<string>, closed: list<string>}  $ask
     * @param  array<array-key, array<array-key, mixed>>  $items  the items sent, each with its block's type
     * @param  list<FilamentItem>  $saved
     * @param  array<array-key, int>  $matched
     * @return array<array-key, int>
     */
    protected function paired(Closure $ask, array $items, array $saved, array $matched): array
    {
        $isRefused = false;
        $heres = array_flip(array_keys($items));

        foreach (array_diff_key($items, $matched) as $key => $item) {
            $places = array_keys(array_filter(array_diff_key($saved, array_flip($matched)), fn (FilamentItem $one): bool => $one->type === ($item['type'] ?? null)));
            $isBetween = fn (int $place): bool => array_filter($matched, fn (int $other, int|string $of): bool => ($heres[$of] < $heres[$key]) !== ($other < $place), ARRAY_FILTER_USE_BOTH) === [];
            $places = [...array_filter($places, $isBetween), ...array_filter($places, fn (int $place): bool => ! $isBetween($place))];

            // Once the form takes one as none of them the call is refused, but
            // for what a hook opens, so the others are not tried for long.
            foreach ($isRefused ? [] : $places as $place) {
                if ($ask($key, $place)['refused'] === []) {
                    $matched[$key] = $place;

                    continue 2;
                }
            }

            $isRefused = true;
            $matched += $places === [] ? [] : [$key => $places[0]];
        }

        return $matched;
    }

    /**
     * Why nobody gets from the items there were to those sent with the
     * buttons the form gives, or null when a person can. The buttons that
     * add, delete and move one are the panel's, and no rule of the form
     * stands behind one that is not there.
     *
     * Two items with the same of their own are one as good as the other, and
     * so are two of a block with nothing of their own: one that is new and
     * one that is gone are then one that was edited.
     *
     * @param  array{add: bool, delete: bool, move: bool}  $allowed
     * @param  list<FilamentItem>  $saved
     * @param  list<int>  $kinds
     * @param  array<array-key, array<array-key, mixed>>  $items  the items sent
     * @param  array<array-key, int>  $matched
     */
    protected function disallowed(array $allowed, array $saved, array $kinds, array $items, array $matched): ?string
    {
        $was = $now = [];

        foreach ($saved as $place => $one) {
            $was[] = $this->losses($one, []) === [] ? "any {$one->type}" : "item {$kinds[$place]}";
        }

        foreach ($items as $key => $item) {
            $type = $item['type'] ?? null;

            $now[] = isset($matched[$key]) ? $was[$matched[$key]] : 'any '.(is_string($type) ? $type : '');
        }

        // Whether each of these is one of those, in the order they have.
        $isIn = function (array $these, array $those): bool {
            foreach ($those as $one) {
                if ($these !== [] && $these[0] === $one) {
                    array_shift($these);
                }
            }

            return $these === [];
        };
        $own = fn (array $kinds): array => array_values(array_filter($kinds, fn (mixed $kind): bool => is_string($kind) && str_starts_with($kind, 'item ')));
        [$anyWas, $anyNow] = [$was, $now];
        sort($anyWas, SORT_STRING);
        sort($anyNow, SORT_STRING);

        return match (true) {
            ! $allowed['add'] && ! $isIn($anyNow, $anyWas) => 'takes no more items here: send the ones it has, or fewer new ones.',
            ! $allowed['delete'] && ! $isIn($anyWas, $anyNow) => 'lets nobody delete an item here: send each one it has, as it was read, with your changes.',
            ! $allowed['move'] && ! ($isIn($own($now), $own($was)) && ($allowed['add'] || $isIn($now, $was)) && ($allowed['delete'] || $isIn($was, $now))) => 'lets nobody move an item here: send them in the order they have.',
            default => null,
        };
    }

    /**
     * The fields of an item that no agent fills and the form saves, by path.
     *
     * @return array<string, FormField>
     */
    protected function closed(Schema $item): array
    {
        return array_filter(
            self::answerable($item, $item->getStatePath().'.'),
            self::isClosed(...),
        );
    }

    /** The block an item of a list is, or nothing where it has no blocks. */
    protected function typeOf(Repeater|BlockList $list, int|string $key): string
    {
        $type = $list instanceof BlockList ? data_get($list->getRawState(), "{$key}.type") : null;

        return is_string($type) ? $type : '';
    }

    protected static function isClosed(FormField $field): bool
    {
        return $field instanceof Hidden || (! self::isFillable($field) && self::isSaved($field));
    }

    /**
     * One item, blank but for its defaults, with its answers set and no hook
     * run: what the form would refuse of them as it stands then. One that
     * was there keeps what no agent fills, sent or not.
     *
     * @param  array<array-key, mixed>  $answers
     * @param  FilamentItem|null  $one  the one it is, or null for a new one
     * @return array<string, string>
     */
    protected function stage(Repeater|BlockList $list, Schema $schema, int|string $key, string $name, array $answers, ?FilamentItem $one = null): array
    {
        $prefix = $schema->getStatePath().'.';
        $isElsewhere = fn (string $path): bool => ! str_starts_with($path, $prefix);
        $this->misshapen = array_filter($this->misshapen, $isElsewhere, ARRAY_FILTER_USE_KEY);
        $this->filled = array_filter($this->filled, $isElsewhere, ARRAY_FILTER_USE_KEY);
        $this->items = array_filter($this->items, $isElsewhere, ARRAY_FILTER_USE_KEY);

        // Sent back whole it is as it was, so there is nothing to fill in.
        if ($one !== null && ! $this->recordless && ! isset($this->guarded[$name]) && $this->isSame($one->data, $answers)) {
            /** @var array<string, mixed> $data */
            $data = $one->data;
            $schema->rawState($data)->clearCachedChildSchemas();
            $this->items[(string) $list->getStatePath()][$key] = ['sent' => $answers, 'had' => $data, 'before' => $data, 'set' => $data, 'taken' => true, 'kept' => $data];

            return [];
        }

        $state = $blank = self::blank($schema);

        $had = $one?->data;

        // What it had closed is there first: a condition can ask for any of it.
        if ($one !== null) {
            foreach (array_filter(array_map(strval(...), array_keys($one->closed)), fn (string $path): bool => self::holds($one->data, $path)) as $path) {
                $state = self::put($state, self::steps($path), self::at($one->data, $path));
            }

            /** @var array<string, mixed> $state */
            $schema->rawState($state)->clearCachedChildSchemas();
        }

        $kept = $had ?? [];

        // What is empty is nobody's, and a new one is as it was sent.
        foreach ($one === null ? $this->empties[$name][$this->typeOf($list, $key)] ?? [] : [] as $path => $isEmpty) {
            if (self::holds($answers, $path) && $this->isNothing(self::at($answers, $path)) && ! $this->isBarredIn(self::name("{$name}.", $path), self::at($answers, $path))) {
                [$state, $kept] = array_map(fn (array $of): array => self::put($of, self::steps($path), self::at($answers, $path)), [$state, $kept]);
                /** @var array<string, mixed> $state */
                $schema->rawState($state)->clearCachedChildSchemas();
            }
        }

        $this->answer($schema, $prefix, "{$name}.", $answers, $had, false);

        // And what the answers close.
        foreach ($this->closed($schema) as $path => $field) {
            if (self::holds($had ?? [], (string) $path)) {
                $field->rawState(self::at($had ?? [], (string) $path));
            }
        }

        $before = array_replace($blank, $had ?? []);
        $this->items[(string) $list->getStatePath()][$key] = ['sent' => $answers, 'had' => $had, 'before' => $before, 'set' => self::values($schema), 'taken' => false, 'kept' => $kept];
        $refused = $this->refused($schema, $prefix, "{$name}.", $answers, $before, had: $had, kept: $kept);
        $this->items[(string) $list->getStatePath()][$key]['taken'] = $refused === [];

        return $refused;
    }

    /**
     * How the form takes an item sent, as a new one or as one that was there:
     * the paths it is refused at, and those nobody fills in it then. An item
     * of a list in it goes by its place.
     *
     * @param  array<array-key, mixed>  $answers
     * @return array{refused: list<string>, closed: list<string>}
     */
    protected function asked(Repeater|BlockList $list, Schema $schema, int|string $key, string $name, array $answers, ?FilamentItem $one): array
    {
        $refused = array_keys($this->stage($list, $schema, $key, $name, $answers, $one));
        $within = [$schema->getStatePath().'.' => ''];
        $items = [$schema];
        $closed = [];

        while (($item = array_shift($items)) !== null) {
            $prefix = $item->getStatePath().'.';

            foreach (self::answerable($item, $prefix) as $path => $field) {
                $closed = self::isClosed($field) ? [...$closed, $within[$prefix].$path] : $closed;

                foreach ($field instanceof Repeater || $field instanceof BlockList ? array_values($field->getItems()) : [] as $place => $inner) {
                    $within[$inner->getStatePath().'.'] = "{$within[$prefix]}{$path}.{$place}.";
                    $items[] = $inner;
                }
            }
        }

        // The innermost item is the last that was found.
        $named = function (string $path) use ($within): string {
            $at = array_filter($within, fn (string $prefix): bool => str_starts_with($path, $prefix), ARRAY_FILTER_USE_KEY);

            return end($at).substr($path, strlen((string) array_key_last($at)));
        };

        return ['refused' => array_map($named, $refused), 'closed' => $closed];
    }

    /**
     * Whether nobody fills what is at a path of an item sent, as the saved
     * one in a place or as a new one, for all its answers.
     *
     * @param  Closure(int|string, int|null): array{refused: list<string>, closed: list<string>}  $ask
     * @return Closure(string): bool
     */
    protected static function isShut(Closure $ask, int|string $key, ?int $place): Closure
    {
        return fn (string $path): bool => self::isAt([...$ask($key, $place)['closed'], ...$ask($key, $place)['refused']], $path);
    }

    /**
     * Whether what a saved item had of its own at a path would be gone without
     * a word for what was sent there: nobody could change it so on that one,
     * and a new one takes it.
     *
     * @param  Closure(int|string, int|null): array{refused: list<string>, closed: list<string>}  $ask
     * @return Closure(string): bool
     */
    protected static function isDropped(Closure $ask, int|string $key, int $place): Closure
    {
        return fn (string $path): bool => ! self::isAt($ask($key, null)['refused'], $path) && self::isShut($ask, $key, $place)($path);
    }

    /** @param list<string> $paths */
    protected static function isAt(array $paths, string $path): bool
    {
        return array_filter($paths, fn (string $at): bool => $at === $path || str_starts_with($at, "{$path}.") || str_starts_with($path, "{$at}.")) !== [];
    }

    /**
     * What was sent that no agent fills, and why, by state path. Filament
     * would save it, or drop it while the call said it saved: a file, a
     * secret, one the form does not have, a Hidden one, whose value is the
     * form's own, one the form does not show, and one it disables, which
     * nobody changes in the panel. One that is sent as it was changes
     * nothing, so a record that was read can be sent back.
     *
     * @param  array<array-key, mixed>  $sent
     * @param  array<array-key, mixed>  $before  what the form or the item held
     * @param  list<int|string>|null  $open  the fields a person could fill before the answers; null for an item of a list
     * @param  array<array-key, mixed>|null  $had  what the saved item it is had
     * @param  array<array-key, mixed>  $kept  what it keeps that no field holds
     * @return array<string, string>
     */
    protected function refused(Schema $schema, string $prefix, string $within, array $sent, array $before, ?array $open = null, ?array $had = null, array $kept = []): array
    {
        $fields = self::answerable($schema, $prefix);
        $refused = [];

        foreach ($this->sent($fields, $sent) as $path => $value) {
            $path = (string) $path;
            $name = self::name($within, $path);
            $field = $fields[$path] ?? null;

            // Filled with the signed-in person, or left as it was, whatever
            // was sent, unless it is one no agent is even asked about, or the
            // tool could not say that it is not an input.
            if (! $this->perRecord && in_array($name, $this->actors, true) && ! $this->runner->keptOut($this->withheld, $name)) {
                continue;
            }

            // What nobody could read is not sent back as it was read.
            $isGuess = ($field === null || ! self::isFillable($field)) && $this->isUnshown($field, $name);

            // One that was there keeps it, and can be sent as it was read.
            // Nothing for a group that holds nothing says nothing.
            if ($field === null && ! $isGuess && $this->barsName($name) === null && ! $this->isBarredIn($name, $value)
                && ((self::holds($kept, $path) && $this->isSame(self::at($kept, $path), $value)) || ($this->isNothing($value) && $this->isBlank($fields, $within, $path, $before, isNew: $open === null && $had === null)))) {
                continue;
            }

            if ($field === null) {
                $this->masked[$name] = true;
                $inside = array_keys(array_filter($fields, fn (FormField $one, string $at): bool => str_starts_with($at, "{$path}.") && self::isFillable($one) && $this->barsName(self::name($within, $at)) === null, ARRAY_FILTER_USE_BOTH))[0] ?? null;
                $refused[$prefix.$path] = $inside === null
                    ? 'This form has no ['.self::plain($path).'] field an agent can fill.'
                    : '['.self::plain($path).'] is a group of fields: send the ones to change inside it, such as ['.self::plain($inside).'], or leave it out.';

                continue;
            }

            // Nobody looks into a list that is refused, so nobody knows what
            // is in it.
            $unread = $field instanceof Repeater || $field instanceof BlockList ? [$name => true] : [];
            $why = $this->bars($field, $name, $within, $value) ?? $this->misshapen[$prefix.$path] ?? null;

            if ($why !== null) {
                $this->masked += $unread;
                $this->barred = true;
                $refused[$prefix.$path] = $why;

                continue;
            }

            if (self::isFillable($field)) {
                $schemas = isset($this->items[$prefix.$path]) && $unread !== [] ? $field->getItems() : [];

                foreach (array_intersect_key($this->items[$prefix.$path] ?? [], $schemas) as $key => $item) {
                    $refused += $this->refused($schemas[$key], $schemas[$key]->getStatePath().'.', "{$name}.", $item['sent'], $item['before'], had: $item['had'], kept: $item['kept']);
                }

                continue;
            }

            $isHidden = ! $field instanceof Hidden && ! self::isShown($field);
            $isSame = $this->isHeld($field, self::at($before, $path), $this->keyed($field, $value));

            if (! $field instanceof BaseFileUpload && ! $isGuess && match (true) {
                // Saved as the form holds it, such as a total it works out, but
                // not what a person could fill until a hook emptied and closed it.
                $field instanceof Hidden ? $field->isDehydrated() : self::isSaved($field) => $isSame && self::holds($before, $path)
                    && (! in_array($path, $open ?? [], true) || $this->isHeld($field, $field->getRawState(), $value)),
                // A list's item loses what it does not save, unless it is an old one, sent back whole.
                $open === null => $this->isNothing($value) || ($had !== null && $this->isSame($had, $sent)),
                // One of these answers closed it, so what it held is about to be lost.
                default => $isSame && ($this->isNothing($value) || ! in_array($path, $open, true)),
            }) {
                continue;
            }

            $this->masked += $isGuess ? [$name => true] : $unread;
            $refused[$prefix.$path] = match (true) {
                $isGuess => 'This form has no ['.self::plain($path).'] field an agent can fill.',
                $isHidden => "This form does not show [{$path}] for these answers, so it would not be saved; send the answer that shows it as well, or leave it out.",
                $field instanceof Hidden => "This form has no [{$path}] field an agent can fill.",
                default => "[{$path}] is disabled in this form, so it cannot be changed here; ".($had === null ? 'leave it out.' : 'this item is one that was there, so send it as it was read.'),
            };
        }

        return $refused;
    }

    /** Whether anything in a value has a name no agent answers. */
    protected function isBarredIn(string $name, mixed $value): bool
    {
        return is_array($value) && $this->unbarred([$name], $value) !== $value;
    }

    /**
     * A value without what it holds under a name no agent answers or is
     * shown: an item of a list by the name its list has, and so is what a
     * block holds.
     *
     * @param  list<string>  $names  the names it is known by
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    protected function unbarred(array $names, array $value): array
    {
        $isBlock = is_string($value['type'] ?? null);

        foreach ($value as $key => $one) {
            $within = is_int($key) ? $names : [...array_map(fn (string $name): string => "{$name}.{$key}", $names), ...($isBlock && $key === 'data' ? $names : [])];

            if (! is_int($key) && array_filter(array_diff($within, $names), fn (string $name): bool => $this->barsName($name) !== null || $this->isUnshown(null, $name)) !== []) {
                unset($value[$key]);
            } elseif (is_array($one)) {
                $value[$key] = $this->unbarred($within, $one);
            }
        }

        return $value;
    }

    /**
     * Whether no tool shows what is under a name, so an agent that sends it
     * has guessed it: a secret, whether the entry accepts one there or not,
     * and what the resource withholds from its own tools. It tells nothing of
     * an item, and a right guess is answered as a wrong one.
     */
    protected function isUnshown(?FormField $field, string $name): bool
    {
        return $this->runner->isUnshown($name, $this->unshown) || ($field !== null && $this->runner->secret($field, $name) !== null);
    }

    /**
     * Whether an item that is none of the saved ones could be one that is
     * gone, so nothing sent for a group or a list of it may empty that one's.
     */
    protected function isUntold(string $within): bool
    {
        return array_filter($this->untold, fn (array $lists, string $name): bool => str_starts_with($within, "{$name}.") && in_array(true, $lists, true), ARRAY_FILTER_USE_BOTH) !== [];
    }

    /**
     * Whether a group or a value no field holds has nothing in it, by what an
     * agent is told of it alone: that there is more is not told. A new item
     * has nothing in any group but what the form starts it with.
     *
     * @param  array<string, FormField>  $fields
     * @param  array<array-key, mixed>  $held
     */
    protected function isBlank(array $fields, string $within, string $path, array $held, bool $isNew): bool
    {
        $inside = array_filter($fields, fn (string $at): bool => str_starts_with($at, "{$path}."), ARRAY_FILTER_USE_KEY);

        if ($isNew && ($inside !== [] || $this->isUntold($within))) {
            return ! $this->isUntold($within);
        }

        if ($inside === []) {
            $there = self::at($held, $path);

            return self::holds($held, $path) && $this->isNothing(is_array($there) ? $this->unbarred([self::name($within, $path)], $there) : $there);
        }

        return array_filter($inside, function (FormField $field, string $at) use ($within, $held): bool {
            $there = self::at($held, $at);
            $name = self::name($within, $at);

            // A list by its items, whatever is in them.
            return ! $field instanceof Hidden && self::isShown($field) && (is_array($there) ? $there !== [] : ! $this->isNothing($there))
                && ! $this->isUnshown($field, $name) && $this->barsName($name) === null;
        }, ARRAY_FILTER_USE_BOTH) === [];
    }

    /**
     * Why no agent answers a field, whatever the other answers are, or null
     * when one may. Asked of each field where the form has it, in a list's
     * item or in a group another answer brought in, since the tool was
     * compiled from the form as it opens and may never have seen it.
     */
    protected function bars(FormField $field, string $name, string $within, mixed $value): ?string
    {
        $isList = $field instanceof Repeater || $field instanceof BlockList;
        $fields = $isList ? $this->listed($field, $name) : $this->runner->fieldsIn($field, $name);
        $secret = null;

        // Written down for nobody, whichever way it is answered.
        foreach ($fields as $path => $one) {
            $reason = $this->runner->secret($one, $path);
            $this->masked += $reason === null ? [] : [$path => true];
            $this->guarded += ($one instanceof Hidden && $this->barsName($path) !== null) || ($one instanceof FormField && $this->isUnshown($one, $path)) ? [$name => true] : [];
            $secret ??= in_array($path, $this->accepted, true) || $this->runner->keptOut($this->withheld, $path) ? null : $reason;
        }

        // Nor what an item holds under such a name though the form has no
        // field for it: a list sent back as it was would keep it.
        foreach ($isList ? $this->rows($field, $value) : [] as [, $row]) {
            $this->guarded += $this->isBarredIn($name, $row) ? [$name => true] : [];
        }

        $this->masked += $this->runner->secretName($name) === null ? [] : [$name => true];

        // Filament reads any other text as no keys at all, which would drop
        // those there are. Nobody knows what is in it.
        $isText = $field instanceof KeyValue && ! self::isKeyed($value);
        $this->masked += $isText ? [$name => true] : [];

        $value = self::mapped($field, $value);
        $isInside = fn (string $one): bool => str_starts_with($one, "{$name}.");
        $withheld = array_values(array_filter($this->withheld, $isInside))[0] ?? null;
        // The items a list replaces are somebody's already, and the ones that
        // take their place would be the caller's or nobody's.
        $actors = match (true) {
            $isList => $this->recordless ? null : $this->runner->heldInItems($fields, array_values(array_filter($this->actors, $isInside)))[0] ?? null,
            default => array_values(array_filter($this->actors, fn (string $one): bool => $isInside($one) && is_array($value) && Arr::has($value, substr($one, strlen($name) + 1))))[0] ?? null,
        };

        return match (true) {
            ($why = $this->barsName($name)) !== null => $why,
            $withheld !== null => "[{$name}] holds [{$withheld}] in its items, which is never taken from an agent here, and a list sent would drop or move the saved values onto other items; leave [{$name}] out.",
            array_filter($fields, fn (Component $one): bool => $one instanceof BaseFileUpload) !== [] => $field instanceof BaseFileUpload && $within === '' && in_array($name, $this->takesFiles, true)
                ? null
                : "[{$name}] holds a file, which no agent sends here; leave [{$name}] out.",
            $secret !== null => self::isSecret($name, $secret),
            $isList && ($unseen = $this->unseen[(string) $field->getStatePath()] ?? null) !== null => "[{$name}] holds [{$unseen}] in its items, which no tool shows, and a list sent would lose the saved ones; leave [{$name}] out.",
            $isText => "[{$name}] takes an object of keys and values; send {} for none, or leave it out.",
            $actors !== null && $isList => "[{$name}] holds [{$actors}] in its items, which is filled from the signed-in user where a record is made, and a list sent would lose whose each item is; leave [{$name}] out.",
            $actors !== null => "[{$actors}] is filled from the signed-in user, never sent.",
            default => null,
        };
    }

    /**
     * A list and the fields of its items, by name: those it is written with,
     * and those each item that was there would have in the form as it stands,
     * since a list that is sent takes the place of them all. A new item has
     * nothing to lose, and what is sent for it is asked about field by field.
     *
     * @return array<string, Component>
     */
    protected function listed(Repeater|BlockList $list, string $name): array
    {
        $path = (string) $list->getStatePath();
        $now = $list->getRawState();
        $this->lists[$path] ??= $now ?? [];
        [$around, $fields] = $this->listed[$path] ?? [null, []];

        if ($around !== null && $around === $this->around($path)) {
            return $fields;
        }

        $items = $list->rawState($this->lists[$path])->getItems();
        // Filament leaves what a list is written with where the last item it
        // built is, so this is asked once that is none of the new ones.
        $fields = $this->runner->fieldsIn($list, $name);

        foreach ($items as $item) {
            $item->clearCachedChildSchemas();

            foreach (self::answerable($item, $item->getStatePath().'.') as $at => $field) {
                $within = self::name("{$name}.", (string) $at);
                $fields = $this->runner->beside($fields, $field instanceof Repeater || $field instanceof BlockList ? $this->listed($field, $within) : [$within => $field]);

                // An agent cannot send back what it was not shown.
                if (! $this->recordless && ! $this->isStarted && ($isSeen = $this->unseen[(string) $field->getStatePath()] ?? (self::isFillable($field) && $this->isUnshown($field, $within) ? $within : null)) !== null) {
                    $this->unseen[$path] ??= $isSeen;
                }
            }
        }

        $list->rawState($now);
        $this->listed[$path] = [$this->around($path), $fields];

        return $fields;
    }

    protected static function isSecret(string $name, string $reason): string
    {
        return "[{$name}] is a secret this tool does not take, because {$reason}: an agent's answers pass through the company that runs it.";
    }

    /** What the settings call the field at a path, in the list named before it. */
    protected static function name(string $within, string $path): string
    {
        return $within.self::plain($path);
    }

    /**
     * What is at a path of an item. What no field holds can have a dot in its
     * name, which is no way into a group.
     *
     * @param  array<array-key, mixed>  $data
     */
    protected static function at(array $data, string $path, mixed $default = null): mixed
    {
        foreach (self::steps($path) as $step) {
            if (! is_array($data) || ! array_key_exists($step, $data)) {
                return $default;
            }

            $data = $data[$step];
        }

        return $data;
    }

    /** @param  array<array-key, mixed>  $data */
    protected static function holds(array $data, string $path): bool
    {
        return self::at($data, $path, $none = new stdClass) !== $none;
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @param  non-empty-list<string>  $steps
     * @return array<array-key, mixed>
     */
    protected static function put(array $data, array $steps, mixed $value): array
    {
        $inner = $data[$steps[0]] ?? null;
        $rest = array_slice($steps, 1);
        $data[$steps[0]] = $rest === [] ? $value : self::put(is_array($inner) ? $inner : [], $rest, $value);

        return $data;
    }

    /** @return non-empty-list<string> */
    protected static function steps(string $path): array
    {
        return array_map(self::plain(...), preg_split('/\\\\.(*SKIP)(*FAIL)|\./s', $path) ?: [$path]);
    }

    /** A name as it is, without what marks a dot in it as no way into a group. */
    protected static function plain(string $name): string
    {
        return preg_replace('/\\\\(.)/s', '$1', $name) ?? $name;
    }

    /**
     * An item with nothing but its defaults, as its button adds one.
     *
     * @return array<string, mixed>
     */
    protected static function blank(Schema $item): array
    {
        $item->rawState([])->clearCachedChildSchemas();
        $item->fill();

        /** @var array<string, mixed> $state */
        $state = self::values($item);

        return $state;
    }

    /** @return array<array-key, mixed> what a form or an item holds */
    protected static function values(Schema $schema): array
    {
        $state = $schema->getRawState();

        return $state instanceof Arrayable ? $state->toArray() : $state;
    }

    /**
     * What the form is answered, in its own order: what was sent, with the
     * signed-in person for each field that is filled from them. A record that
     * is there keeps whose it is: what allowed the call was asked "may
     * update", never "may reassign".
     *
     * @param  array<string, FormField>  $fields
     * @param  array<array-key, mixed>  $sent
     * @return array<array-key, mixed>
     */
    protected function answers(array $fields, array $sent, string $within): array
    {
        $answers = $this->sent($fields, $sent);

        foreach ($fields as $path => $field) {
            if (in_array(self::name($within, (string) $path), $this->actors, true)) {
                $answers[$path] = $this->actor;

                if (! $this->recordless || $this->actor === null) {
                    unset($answers[$path]);
                }
            } elseif ($this->recordless && $field instanceof KeyValue && ! array_key_exists($path, $answers) && ($own = $this->actorsIn(self::name($within, (string) $path))) !== []) {
                // It has no field for whose the record is, only a key.
                $answers[$path] = array_diff_key((array) self::mapped($field, $field->getRawState()), array_flip($own));
            }
        }

        return array_replace(array_intersect_key($fields, $answers), $answers);
    }

    /**
     * What was sent, by the path of the field it is for and in the form's
     * order.
     *
     * @param  array<string, FormField>  $fields
     * @param  array<array-key, mixed>  $sent
     * @return array<array-key, mixed>
     */
    protected function sent(array $fields, array $sent): array
    {
        $answers = $this->opened($fields, $sent);

        return array_replace(array_intersect_key($fields, $answers), $answers);
    }

    /**
     * What was sent by path, a group of fields opened at every level, so the
     * ones not sent keep what the form holds; the answer to one field, such
     * as a list, is never opened. An empty group says nothing, unless it is
     * what was saved.
     *
     * @param  array<string, FormField>  $fields
     * @param  array<array-key, mixed>  $sent
     * @return array<array-key, mixed>
     */
    protected function opened(array $fields, array $sent, string $at = '', bool $isSaved = false): array
    {
        $answers = [];

        foreach ($sent as $name => $value) {
            // A dot in a name is not a way into a group: what is withheld or
            // secret is looked for level by level.
            $path = $at.addcslashes((string) $name, '.\\');
            $isOver = array_filter(array_keys($fields), fn (int|string $field): bool => str_starts_with((string) $field, "{$path}.")) !== [];

            if (($isOver || ! isset($fields[$path])) && is_array($value) && ($value === [] ? $isOver || ! $isSaved : ! array_is_list($value))) {
                $answers += $this->opened($fields, $value, "{$path}.", $isSaved);
            } else {
                $answers[$path] = $value;
            }
        }

        return $answers;
    }

    /**
     * The keys and values of a KeyValue as a map, which it also takes, and
     * holds, as rows of the two or as the text of either. Anything else is as
     * it is.
     */
    protected static function mapped(FormField $field, mixed $value): mixed
    {
        return $field instanceof KeyValue ? (new KeyValueStateCast)->get($value) : $value;
    }

    /** Whether a KeyValue takes a value: keys and values, the text of them, or nothing. */
    protected static function isKeyed(mixed $value): bool
    {
        return blank($value) || is_array(is_string($value) ? json_decode($value, true) : $value);
    }

    /**
     * What was sent as the form holds it: a KeyValue's as rows, and the items
     * of a list of single values each keyed by its field. One of those can be
     * sent as it is read, or keyed already, as the tool describes an item, and
     * a map is that but where the field holds one. Anything else is as it was
     * sent.
     */
    protected function keyed(FormField $field, mixed $value): mixed
    {
        if ($field instanceof KeyValue && self::isKeyed($value)) {
            return (new KeyValueStateCast)->set($value);
        }

        $only = $field instanceof Repeater ? $field->getSimpleField() : null;
        $isKeyed = fn (mixed $item): bool => is_array($item) && ($only instanceof KeyValue ? array_keys($item) === [$only->getName()] : ! array_is_list($item));

        return $only === null || ! is_array($value) ? $value : array_map(
            fn (mixed $item): mixed => $isKeyed($item) ? $item : [$only->getName() => $item],
            $value,
        );
    }

    /** Whether a value is what a form holds for a field nobody filled, or for a group of them. */
    protected function isNothing(mixed $value): bool
    {
        return is_array($value)
            ? array_filter($value, fn (mixed $one): bool => ! $this->isNothing($one)) === []
            : in_array($value, [null, '', false], true);
    }

    /**
     * Whether a value sent is the one that is held. A form holds a number as
     * text or with its decimals, a toggle that is off as nothing, a list's
     * items under keys of its own, a single value among them keyed by its
     * field, keys and values as rows, and every field of an item, those
     * nobody filled included.
     */
    protected function isSame(mixed $held, mixed $sent): bool
    {
        $held = $held instanceof BackedEnum ? $held->value : $held;

        if (is_array($held) && is_array($sent)) {
            // Only a KeyValue holds a list for what is sent as a map.
            $held = $sent !== [] && ! array_is_list($sent) && array_is_list($held) ? (new KeyValueStateCast)->get($held) : $held;
            $isItems = Str::isUuid(array_key_first($held));
            // Two lists the form holds each have keys it made up.
            $isList = array_is_list($sent) || ($isItems && Str::isUuid(array_key_first($sent)));
            [$held, $sent] = $isList ? [array_values($held), array_values($sent)] : [$held, $sent];

            foreach (array_keys($held + $sent) as $key) {
                $isBoth = array_key_exists($key, $held) && array_key_exists($key, $sent);
                $isSingle = $isItems && $isBoth && ! is_array($sent[$key]) && is_array($held[$key]) && count($held[$key]) === 1;

                if ($isBoth ? ! $this->isSame($isSingle ? reset($held[$key]) : $held[$key], $sent[$key]) : ($isList || ! $this->isNothing($held[$key] ?? $sent[$key] ?? null))) {
                    return false;
                }
            }

            return true;
        }

        // On and off are kept as a one and a zero as well, and as nothing,
        // but no other text is either.
        if (is_bool($held) || is_bool($sent)) {
            $asked = array_map(fn (mixed $one): ?bool => match (true) {
                in_array($one, [true, 1, '1'], true) => true,
                in_array($one, [false, 0, '0', null, ''], true) => false,
                default => null,
            }, [$held, $sent]);

            return $asked[0] !== null && $asked[0] === $asked[1];
        }

        return match (true) {
            $held === $sent, in_array($held, [null, ''], true) && in_array($sent, [null, ''], true) => true,
            ! is_scalar($held) || ! is_scalar($sent) => false,
            // Only a number sent as one: `007` typed for `7` is another text.
            // A whole one is compared by its digits, which a float would round.
            is_int($sent) && is_numeric($held) => preg_replace('/\.0*$/', '', (string) $held) === (string) $sent,
            is_float($sent) && is_numeric($held) => (float) $held === $sent && abs($sent) < 2 ** 53,
            default => (string) $held === (string) $sent,
        };
    }

    /** Whether a value sent is the one a field holds. Keys and values are, in whatever order an object has them. */
    protected function isHeld(?FormField $field, mixed $held, mixed $sent): bool
    {
        return $field instanceof KeyValue && self::isKeyed($sent)
            ? $this->isSame(self::mapped($field, $held), self::mapped($field, $sent))
            : $this->isSame($held, $sent);
    }

    /**
     * Keeps each file field, and each list holding one, from saving anything
     * of its own: a media library field writes through its relationship, not
     * the form's data, and drops every file its state does not name. Only a
     * field that was sent a file saves as it does for a person. The rest are
     * saved as what the form was filled with.
     *
     * @param  list<string>  $received  the state paths of the fields that were sent one
     * @param  array<string, list<mixed>>  $filled
     */
    protected function leaveFiles(Schema $schema, array $received, array $filled): void
    {
        foreach ($schema->getComponents(withActions: false, withHidden: true) as $component) {
            $isLeft = $component instanceof FormField && $this->runner->holdsFile($component) && ! in_array($component->getStatePath(), $received, true);

            if ($isLeft) {
                $component->saveRelationshipsUsing(null)->saveRelationshipsBeforeChildrenUsing(null);
            }

            if ($isLeft && $component instanceof BaseFileUpload) {
                $component->reorderUploadedFilesUsing(null);
                $held = $filled[(string) $component->getStatePath()] ?? null;

                if ($held === []) {
                    $component->dehydrated(false);
                } elseif ($held !== null) {
                    $component->dehydrateStateUsing(fn (): mixed => $held[0]);
                }
            }

            foreach ($component instanceof Component ? $component->getChildSchemas(withHidden: true) : [] as $child) {
                $this->leaveFiles($child, $received, $filled);
            }
        }
    }
}
