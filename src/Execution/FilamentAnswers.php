<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use BackedEnum;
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
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use ReflectionProperty;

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
     * answers set and no hook run, and whether it is one that was there, sent
     * back whole.
     *
     * @var array<string, array<array-key, array{sent: array<array-key, mixed>, had: array<array-key, mixed>|null, before: array<array-key, mixed>, set: array<array-key, mixed>, whole: bool}>>
     */
    protected array $items = [];

    /** @var array<string, array<array-key, true>> the answers given with their hooks, by where the form or the item keeps them */
    protected array $given = [];

    /** @var array<string, array<array-key, mixed>> what the form held around each list when its items were answered, by the list's state path */
    protected array $around = [];

    /** @var array<string, true> the lists whose items have a Hidden field of a name no agent sends */
    protected array $guarded = [];

    /** @var array<string, mixed> what each list held before it was answered, by its state path */
    protected array $lists = [];

    /** @var array<string, list<string>> the fields no agent fills of each item that was there, by the list's name and the item's key, before any answer */
    protected array $shut = [];

    /** @var array<string, true> the names of the answers the audit trail keeps to itself */
    protected array $masked = [];

    /** @var array<string, string> why a list sent is not one its field takes, by its state path, kept until every other answer is in and is asked about too */
    protected array $misshapen = [];

    /** Whether an answer was refused for what it or its field is, which no other answer changes. */
    protected bool $barred = false;

    /**
     * @param  array<string, list<TemporaryUploadedFile>>  $files  what was sent for each file field, by its name
     * @param  list<string>  $takesFiles  the names of the fields the tool takes files for
     * @param  list<string>  $withheld  the names no agent fills
     * @param  list<string>  $accepted  the names of the secrets the entry takes anyway
     * @param  list<string>  $actors  the names filled from the signed-in person
     * @param  bool  $recordless  whether the form makes a record rather than changing one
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
        protected array $accepted,
        protected array $actors,
        protected int|string|null $actor,
        protected bool $recordless,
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
                throw ValidationException::withMessages(array_map(fn (string $why): array => [$why], $refused));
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

            foreach (array_diff_key(array_intersect_key($this->answers($fields, $sent, $within), $fields), $given) as $path => $value) {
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
                $was = Arr::get($held ?? [], $path);
                $isList = $field instanceof Repeater || $field instanceof BlockList;
                $value = $this->keyed($field, $isList ? $value : $this->withActors($field, $name, self::mapped($field, $value), self::mapped($field, $was)));

                // Not a list with a Hidden secret, which is refused by name in
                // an item, right or not.
                if ($held !== null && ! isset($this->guarded[$name]) && Arr::has($held, $path) && $this->isSame($was, $value) && $this->isSame($field->getRawState(), $value)) {
                    $same[$path] = true;
                    $stood += $isList ? [] : [$path => $field->getRawState()];

                    continue;
                }

                // Nothing sent for a list there is nothing in. An item nobody
                // filled is one, but for the blank ones a new record starts with.
                if ($isList && ! is_array($value) && $this->isNothing($value) && ($this->recordless ? $this->isNothing($was) : Arr::wrap($was) === [])) {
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
        for ($node = $field; $node !== null; $node = $node->getContainer()->getParentComponent()) {
            if ((new ReflectionProperty($node, 'afterStateUpdated'))->getValue($node) !== []) {
                $this->livewire->updatedInteractsWithSchemas($path);

                return;
            }
        }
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
        $refuse = function (string $why) use ($list, $name): never {
            // Refused for its shape, so nobody knows what is in it.
            $this->masked[$name] = true;

            throw ValidationException::withMessages([(string) $list->getStatePath() => ["[{$list->getName()}] {$why}"]]);
        };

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

        // The picker stops offering a block there is the most of, and nothing
        // else asks. Once every answer is in as well.
        foreach ($fires && $list instanceof BlockList ? $list->getBlocks() : [] as $block) {
            $count = fn (array $of): int => count(array_filter($of, fn (mixed $item): bool => is_array($item) && ($item['type'] ?? null) === $block->getName()));
            $most = $block->getMaxItems();

            if ($most !== null && $count($items) > max($most, $count($held ?? []))) {
                $refuse("takes no more than {$most} of the block [{$block->getName()}].");
            }
        }

        $this->items[(string) $list->getStatePath()] = [];
        $matched = $this->matched($list, $schemas, $name, $items, $answers, $saved, $allowed);
        $why = $fires && $allowed !== null ? $this->disallowed($allowed, $saved, $items, $matched) : null;

        if ($why !== null) {
            $refuse($why);
        }

        if ($fires) {
            $this->fire($list, $name);
        }
    }

    /**
     * Gives the items of a list their answers with the hooks, or those a
     * later hook has opened since, one of another item's included. A field a
     * hook closes that was sent nothing keeps what the item had, as it does
     * where an answer closes it, unless a hook wrote something else there.
     */
    protected function fire(Repeater|BlockList $list, string $name): void
    {
        $at = (string) $list->getStatePath();
        $this->around[$at] = $this->around($at);

        foreach (array_intersect_key($list->getItems(), $this->items[$at]) as $key => $schema) {
            $item = $this->items[$at][$key];
            $prefix = $schema->getStatePath().'.';
            $this->answer($schema, $prefix, "{$name}.", $item['sent'], $item['had'], true);

            foreach (array_diff_key($this->closed($schema), $this->given[$prefix]) as $path => $field) {
                if (Arr::has($item['had'] ?? [], (string) $path) && $field->getRawState() === Arr::get($item['set'], (string) $path)) {
                    $field->rawState(Arr::get($item['had'] ?? [], (string) $path));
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
     * @param  list<array{type: string|null, data: array<array-key, mixed>, closed: array<string, mixed>, opened: list<string>, own: array<string, mixed>, kind: int}>  $saved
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
            $one = $was === 0 ? ['type' => null, 'data' => [], 'closed' => []] : $saved[$place % $was];
            $closed = [];

            foreach ($one['closed'] as $path => $value) {
                Arr::set($closed, $path, $value);
            }

            $states[0][] = $row($one['type'], $one['data']);
            $states[1][] = $row($one['type'], $closed);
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
     * The items that were there, by their place, with what each had that no
     * agent fills, what of that an answer outside the list has opened, and
     * what of it is its own: other than a new item starts with. It is asked
     * of each as it was, since one closed value can open the field of
     * another, and it is all that tells two items apart: what a person can
     * type is in one item as well as in the other. So those with the same of
     * their own, and in the lists they hold, are of one kind, named by the
     * first of them.
     *
     * @param  array<array-key, mixed>  $held
     * @return list<array{type: string|null, data: array<array-key, mixed>, closed: array<string, mixed>, opened: list<string>, own: array<string, mixed>, kind: int}>
     */
    protected function saved(Repeater|BlockList $list, string $name, array $held): array
    {
        $schemas = $list->rawState($held)->getItems();
        $saved = $lists = [];

        foreach ($held as $key => $one) {
            $type = $list instanceof BlockList && is_array($one) && is_string($one['type'] ?? null) ? $one['type'] : null;
            $data = $list instanceof BlockList && is_array($one) ? $one['data'] ?? [] : $one;
            $data = is_array($data) ? $data : [];
            $closed = $opened = $new = $inner = [];

            // None for a block the form no longer has.
            if (isset($schemas[$key])) {
                $paths = array_map(strval(...), array_keys($this->closed($schemas[$key])));
                $opened = array_values(array_diff($this->shut["{$name}.{$key}"] ?? [], $paths));
                $paths = [...$paths, ...$opened];
                $closed = array_map(fn (string $path): mixed => Arr::get($data, $path), array_combine($paths, $paths));
                $inner = $this->inner($schemas[$key]);
                $schemas[$key]->rawState([])->clearCachedChildSchemas();
                $schemas[$key]->fill();
                $new = self::values($schemas[$key]);

                // What a new record's items start with can be made up anew
                // each time, such as a key, and says nothing of which it is.
                if ($this->recordless) {
                    $schemas[$key]->rawState([])->clearCachedChildSchemas();
                    $schemas[$key]->fill();
                    $again = self::values($schemas[$key]);
                    $closed = array_filter($closed, fn (string $path): bool => $this->isSame(Arr::get($new, $path), Arr::get($again, $path)), ARRAY_FILTER_USE_KEY);
                }
            }

            $own = array_filter($closed, function (mixed $value, string|int $path) use ($new): bool {
                $default = Arr::get($new, (string) $path);

                return ! ($this->isNothing($value) && $this->isNothing($default)) && ! $this->isSame($default, $value);
            }, ARRAY_FILTER_USE_BOTH);
            $kind = count($saved);

            foreach ($saved as $place => $one) {
                if ($one['type'] === $type && array_keys($one['own']) === array_keys($own) && $this->isSame($one['own'], $own) && $this->isSame($lists[$place], $inner)) {
                    $kind = $place;

                    break;
                }
            }

            $lists[] = $inner;
            $saved[] = ['type' => $type, 'data' => $data, 'closed' => $closed, 'opened' => $opened, 'own' => $own, 'kind' => $kind];
        }

        return $saved;
    }

    /**
     * What no agent fills of the items in the lists an item holds, by the
     * list's path.
     *
     * @return array<array-key, list<array<array-key, mixed>>>
     */
    protected function inner(Schema $item): array
    {
        $inner = [];

        foreach (self::answerable($item, $item->getStatePath().'.') as $path => $list) {
            foreach ($list instanceof Repeater || $list instanceof BlockList ? $list->getItems() : [] as $one) {
                $inner[$path][] = [...array_map(fn (FormField $field): mixed => $field->getRawState(), $this->closed($one)), ...$this->inner($one)];
            }
        }

        return $inner;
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
     * @param  list<array{type: string|null, data: array<array-key, mixed>, closed: array<string, mixed>, opened: list<string>, own: array<string, mixed>, kind: int}>  $saved
     * @param  array<array-key, array<array-key, mixed>>  $items  the items sent
     * @param  array<array-key, array{place: int, told: bool}>  $matched
     */
    protected function disallowed(array $allowed, array $saved, array $items, array $matched): ?string
    {
        $was = $now = [];

        foreach ($saved as $one) {
            $was[] = $one['own'] === [] ? "any {$one['type']}" : "item {$one['kind']}";
        }

        foreach ($items as $key => $item) {
            $type = $item['type'] ?? null;

            // One that cannot be told keeps nothing of its own, so the one
            // that had it is gone.
            $now[] = match ($matched[$key]['told'] ?? null) {
                true => $was[$matched[$key]['place']],
                false => "none {$key}",
                null => 'any '.(is_string($type) ? $type : ''),
            };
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
            fn (FormField $field): bool => $field instanceof Hidden || (! self::isFillable($field) && self::isSaved($field)),
        );
    }

    /**
     * Fills every item, and tells which saved one each is: a new one has
     * none. What no agent fills, such as the key an item is saved under or a
     * price the form works out, belongs to its own item, so it is taken from
     * one that had it, and from each of them once. Taken from any item, it
     * could be moved to another, or copied.
     *
     * It is told in rounds, so that the order they are sent in decides
     * nothing: first those that can be no new one, then those sent with what
     * a new one has as well, and of either first those that can be of one
     * kind only, then those nearest to theirs. One that is left with a single saved one it can be is that
     * one, edited. Where more are as near to a kind as there are of it, or
     * one is as near to two kinds, nobody can tell which has what is its
     * own, so each of them keeps only what was sent, and is one of them for
     * the list's buttons where that was all of it.
     *
     * @param  array<array-key, Schema>  $schemas
     * @param  array<array-key, array<array-key, mixed>>  $items  the items sent, each with its block's type
     * @param  array<array-key, array<array-key, mixed>>  $answers  what was sent for the fields of each
     * @param  list<array{type: string|null, data: array<array-key, mixed>, closed: array<string, mixed>, opened: list<string>, own: array<string, mixed>, kind: int}>  $saved
     * @param  array{add: bool, delete: bool, move: bool}|null  $allowed  what a person can do to them
     * @return array<array-key, array{place: int, told: bool}> the saved ones, by the key of the item each is, and whether it is that one or only as near to it as to another
     */
    protected function matched(Repeater|BlockList $list, array $schemas, string $name, array $items, array $answers, array $saved, ?array $allowed): array
    {
        $could = $matched = $torn = $tried = $kept = $lost = [];
        $free = $saved;
        $isFixed = $allowed !== null && ! ($allowed['add'] && $allowed['delete']);
        // As many as there were, where none can go or none can come, so they
        // are the same ones.
        $isPinned = $isFixed && ! $allowed['move'] && count($items) === count($saved);

        $heres = array_flip(array_keys($schemas));

        foreach ($heres as $key => $here) {
            $type = $list instanceof BlockList ? $items[$key]['type'] ?? null : null;
            $could[$key] = $this->could($list, $schemas[$key], $key, $name, $answers[$key], array_filter($saved, fn (array $one): bool => $one['type'] === $type), $here, $isFixed, $isPinned);
        }

        $isNew = fn (int|string $key): bool => $this->stage($list, $schemas[$key], $key, $name, $answers[$key], null) === [];
        $isTaken = fn (int|string $key, int $place): bool => $this->stage($list, $schemas[$key], $key, $name, $answers[$key], $saved[$place]['data'], $saved[$place]['opened'], $could[$key][$place][2] < 0) === [];

        // Once the form takes one neither as any of them nor as a new one,
        // the call is refused but for what a hook opens. A list that is all
        // wrong would be tried as many times as it is long for every item,
        // so there is an end to it then, and what is left is only tried as
        // the one it is nearest to.
        $isRefused = false;
        $tries = 0;
        $isLost = function (int|string $key) use ($could, $isTaken, &$isRefused, &$tries): bool {
            foreach (array_keys($could[$key]) as $place) {
                if ($isRefused && $tries++ > 100) {
                    return true;
                }

                if ($isTaken($key, $place)) {
                    return false;
                }
            }

            return $isRefused = true;
        };

        while (true) {
            $near = $rank = [];

            foreach (array_diff_key($could, $matched, $torn) as $key => $places) {
                foreach (array_intersect_key($places, $free) as $place => $far) {
                    $near[$key][$saved[$place]['kind']] ??= $far;
                }
            }

            foreach ($near as $key => $kinds) {
                $far = min($kinds);
                [$doubt, $wrong, $apart] = $far;

                if (count(array_keys($kinds, $far, true)) === 1) {
                    $rank[$key] = [$doubt, $wrong, count(array_filter($kinds, fn (array $one): bool => $one[1] === $wrong)) > 1, $apart];
                }
            }

            $best = $rank === [] ? null : min($rank);
            $read = array_filter(array_diff_key($could, $matched), fn (array $places): bool => (Arr::first(array_intersect_key($places, $free + $kept))[0] ?? 2) < 2);

            // One sent without anything a saved one had is told only from
            // what the others leave.
            if ($best === null || ($best[0] === 2 && $read !== [])) {
                break;
            }

            $claims = [];

            foreach (array_keys($rank, $best, true) as $key) {
                $claims[array_key_first($near[$key])][] = $key;
            }

            foreach ($claims as $kind => $keys) {
                $those = array_filter($free, fn (array $one): bool => $one['kind'] === $kind);
                $far = $near[$keys[0]][$kind];
                $rivals = array_keys(array_filter($torn, fn (array $places): bool => array_filter($places, fn (array $one, int $place): bool => $saved[$place]['kind'] === $kind && $one <= $far, ARRAY_FILTER_USE_BOTH) !== []));
                // So is one that is nearer, though as near to another as well.
                $rivals = [...$rivals, ...array_keys(array_filter(array_diff_key($near, $rank), fn (array $kinds): bool => isset($kinds[$kind]) && $kinds[$kind] < $far))];
                $others = array_filter([...$keys, ...$rivals], fn (int|string $key): bool => $answers[$key] !== $answers[$keys[0]]);

                if ($others !== [] && count($keys) + count($rivals) > count($those)) {
                    $torn += array_intersect_key($could, array_flip($keys));
                    $kept += $those;
                    $free = array_diff_key($free, $those);

                    continue;
                }

                // Of those sent as the same, the one in its place first.
                usort($keys, fn (int|string $one, int|string $other): int => abs($heres[$one] - array_key_first($those)) <=> abs($heres[$other] - array_key_first($those)));

                foreach ($keys as $key) {
                    foreach (array_keys(array_intersect_key($could[$key], $free, $those)) as $place) {
                        // A value this one had closes a field that was sent.
                        if (! $isTaken($key, $place)) {
                            $tried[$key] ??= $place;

                            if ($isNew($key) || ! ($lost[$key] ??= $isLost($key))) {
                                unset($could[$key][$place]);

                                continue;
                            }

                            $isTaken($key, $place);
                        }

                        $matched[$key] = ['place' => $place, 'told' => true];
                        unset($free[$place]);

                        break;
                    }
                }
            }
        }

        foreach (array_diff_key($could, $matched) as $key => $places) {
            $fields = self::answerable($schemas[$key], $schemas[$key]->getStatePath().'.');
            $given = $this->answers($fields, $answers[$key], "{$name}.");
            // One that was sent with all that is its own loses nothing by
            // it, whichever it is, so those come first.
            $closed = $this->closed($schemas[$key]);
            $isWhole = fn (int $place): bool => array_diff_key(array_intersect_key($saved[$place]['own'], $closed), $given) === [];
            $open = array_intersect_key($places, $free + $kept);
            $open = array_filter($open, $isWhole, ARRAY_FILTER_USE_KEY) + $open;

            $part = function (int $place) use ($fields, $given, $saved): array {
                $had = [];

                foreach ($given as $path => $value) {
                    if (Arr::has($saved[$place]['data'], (string) $path)) {
                        $was = Arr::get($saved[$place]['data'], (string) $path);
                        $field = $fields[$path] ?? null;
                        Arr::set($had, (string) $path, $field instanceof Repeater || $field instanceof BlockList ? self::part($was, $value) : $was);
                    }
                }

                return $had;
            };

            foreach ($isRefused && $tries > 100 ? array_slice($open, 0, 1, true) : $open as $place => $one) {
                $tries++;

                if ($this->stage($list, $schemas[$key], $key, $name, $answers[$key], $part($place), whole: $one[2] < 0) === []) {
                    $matched[$key] = ['place' => $place, 'told' => $isWhole($place)];
                    unset($free[$place], $kept[$place]);

                    continue 2;
                }
            }

            // A new one after all.
            if (($open === [] && ! isset($tried[$key])) || $isNew($key)) {
                continue;
            }

            $isRefused = true;
            $isTried = isset($tried[$key]) && isset(($free + $kept)[$tried[$key]]);
            $place = $isTried ? $tried[$key] : array_key_first($open);

            // Or else refused, but for what a hook opens: as the first one it
            // was tried as, which says more, or as one of those as near.
            if ($place !== null) {
                $had = $isTried ? $saved[$place]['data'] : $part($place);
                $this->stage($list, $schemas[$key], $key, $name, $answers[$key], $had, $isTried ? $saved[$place]['opened'] : []);
                $matched[$key] = ['place' => $place, 'told' => $isTried || $isWhole($place)];
                unset($free[$place], $kept[$place]);
            }
        }

        return $matched;
    }

    /**
     * What a list held, with only what is sent for any of its items in each:
     * where nobody knows which item had it, what one of its own list has that
     * was not sent is nobody's either.
     */
    protected static function part(mixed $had, mixed $sent): mixed
    {
        // The keys and values of a KeyValue are held as rows.
        if (! is_array($had) || ! is_array($sent) || (array_is_list($had) && ! array_is_list($sent))) {
            return $had;
        }

        if (array_is_list($sent)) {
            $all = array_merge_recursive(...array_values(array_filter($sent, is_array(...))));

            return $all === [] ? $had : array_map(fn (mixed $one): mixed => self::part($one, $all), $had);
        }

        foreach ($had = array_intersect_key($had, $sent) as $key => $value) {
            $had[$key] = self::part($value, $sent[$key]);
        }

        return $had;
    }

    /**
     * Fills an item as a new one, and tells the saved ones it can be when it
     * is sent with what no agent fills, since only an item that was read has
     * it. What a saved one had otherwise can still be one its other answers
     * open, so such a one comes last, and the form says so when it is tried.
     *
     * One sent without any of it is new, except where nobody adds or deletes
     * one: there it can be one whose own its answers open, as unlocking a
     * price does, since it then has nothing to be known by. Where nobody
     * moves one either, it is the one in its place.
     *
     * @param  array<array-key, mixed>  $answers
     * @param  array<int, array{type: string|null, data: array<array-key, mixed>, closed: array<string, mixed>, opened: list<string>, own: array<string, mixed>, kind: int}>  $saved  the items that were there and have its fields, by their place
     * @param  int  $here  its own place
     * @return array<int, array{int, int, int}> how far each one is from it, by its place, the nearest first: whether it is one of them for certain, could as well be a new one or is sent without anything of it, how much of what it had closed was sent otherwise, and how many of the answers it had otherwise, or less than none for one sent back whole
     */
    protected function could(Repeater|BlockList $list, Schema $schema, int|string $key, string $name, array $answers, array $saved, int $here, bool $isFixed, bool $isPinned): array
    {
        $refused = $this->stage($list, $schema, $key, $name, $answers, null);
        $prefix = $schema->getStatePath().'.';
        $fields = self::answerable($schema, $prefix);
        $given = $this->answers($fields, $answers, "{$name}.");

        foreach (array_intersect_key($fields, $given) as $path => $field) {
            $given[$path] = $this->keyed($field, $given[$path]);

            if (Arr::has($answers, (string) $path)) {
                Arr::set($answers, (string) $path, $given[$path]);
            }
        }

        $closed = $this->closed($schema);
        $claimed = array_filter($given, fn (mixed $value, int|string $path): bool => isset($closed[$path]) || isset($refused[$prefix.$path]), ARRAY_FILTER_USE_BOTH);
        $isBlank = $this->isNothing($claimed);
        $could = [];

        foreach ($saved as $place => $one) {
            $other = array_filter($given, fn (mixed $value, int|string $path): bool => ! $this->isHeld($fields[$path] ?? null, Arr::get($one['data'], (string) $path), $value), ARRAY_FILTER_USE_BOTH);

            // No answer opens a Hidden field, so with another value there it
            // is another item.
            if (array_filter(array_intersect_key($fields, $other), fn (FormField $field): bool => $field instanceof Hidden) !== []) {
                continue;
            }

            $asked = array_intersect_key($claimed, $one['closed']);
            $wrong = count(array_intersect_key($asked, $other));
            // One an answer outside the list opened is an answer like any
            // other, but tells whose it is where it was sent as it was.
            $asked += array_diff_key(array_intersect_key($given, array_flip($one['opened'])), $other);
            $isWhole = $this->isSame($one['data'], $answers);
            $isRead = $refused !== [] || ($asked !== [] && $wrong === 0);
            $isLeft = $isBlank && (($isPinned && $place === $here) || ($isFixed && array_intersect_key($one['own'], $closed) === []));

            if ($isRead || $isLeft) {
                $could[$place] = [match (true) {
                    ! $isRead => 2,
                    // So is one sent with every answer it takes, each as it was.
                    $refused !== [], $isWhole, $other === [] && array_diff_key($fields, $closed, $given) === [] => 0,
                    default => 1,
                }, $wrong, $isWhole ? -1 : count($other)];
            }
        }

        if ($isPinned && isset($could[$here])) {
            return [$here => $could[$here]];
        }

        // Of several as near, the one in its place.
        uksort($could, fn (int $one, int $other): int => [$could[$one], $one !== $here, $one] <=> [$could[$other], $other !== $here, $other]);

        return $could;
    }

    /**
     * One item, blank but for its defaults, with its answers set and no hook
     * run: what the form would refuse of them as it stands then. One that
     * was there keeps what no agent fills, sent or not.
     *
     * @param  array<array-key, mixed>  $answers
     * @param  array<array-key, mixed>|null  $had
     * @param  list<string>  $opened  the fields an answer outside the list has opened, which keep what they had where nothing is sent for them
     * @return array<string, string>
     */
    protected function stage(Repeater|BlockList $list, Schema $schema, int|string $key, string $name, array $answers, ?array $had, array $opened = [], bool $whole = false): array
    {
        $prefix = $schema->getStatePath().'.';
        $this->misshapen = array_filter($this->misshapen, fn (string $path): bool => ! str_starts_with($path, $prefix), ARRAY_FILTER_USE_KEY);
        $schema->rawState([])->clearCachedChildSchemas();
        $schema->fill();
        $state = $blank = self::values($schema);

        // What it had closed is asked of it as it was, so no answer opens a
        // field, and is there first: a condition can ask for any of it.
        if ($had !== null) {
            /** @var array<string, mixed> $had */
            $schema->rawState($had)->clearCachedChildSchemas();

            foreach ([...array_keys($this->closed($schema)), ...$opened] as $path) {
                if (Arr::has($had, (string) $path)) {
                    Arr::set($state, (string) $path, Arr::get($had, (string) $path));
                }
            }

            /** @var array<string, mixed> $state */
            $schema->rawState($state)->clearCachedChildSchemas();
        }

        $this->answer($schema, $prefix, "{$name}.", $answers, $had, false);

        // And what the answers close.
        foreach ($this->closed($schema) as $path => $field) {
            if (Arr::has($had ?? [], (string) $path)) {
                $field->rawState(Arr::get($had ?? [], (string) $path));
            }
        }

        $before = array_replace($blank, $had ?? []);
        $this->items[(string) $list->getStatePath()][$key] = ['sent' => $answers, 'had' => $had, 'before' => $before, 'set' => self::values($schema), 'whole' => $whole];

        return $this->refused($schema, $prefix, "{$name}.", $answers, $before, whole: $whole);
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
     * @param  bool  $whole  whether an item is one that was there, sent back as it was
     * @return array<string, string>
     */
    protected function refused(Schema $schema, string $prefix, string $within, array $sent, array $before, ?array $open = null, bool $whole = false): array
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

            if ($field === null) {
                $this->masked[$name] = true;
                $refused[$prefix.$path] = "This form has no [{$path}] field an agent can fill.";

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
                    $refused += $this->refused($schemas[$key], $schemas[$key]->getStatePath().'.', "{$name}.", $item['sent'], $item['before'], whole: $item['whole']);
                }

                continue;
            }

            $isHidden = ! $field instanceof Hidden && ! self::isShown($field);
            $isSame = $this->isHeld($field, Arr::get($before, $path), $this->keyed($field, $value));

            if (! $field instanceof BaseFileUpload && match (true) {
                // Saved as the form holds it, such as a total it works out, but
                // not what a person could fill until a hook emptied and closed it.
                $field instanceof Hidden ? $field->isDehydrated() : self::isSaved($field) => $isSame && Arr::has($before, $path)
                    && (! in_array($path, $open ?? [], true) || $this->isHeld($field, $field->getRawState(), $value)),
                // A list's item loses what it does not save, unless it is an old one, sent back whole.
                $open === null => $this->isNothing($value) || $whole,
                // One of these answers closed it, so what it held is about to be lost.
                default => $isSame && ($this->isNothing($value) || ! in_array($path, $open, true)),
            }) {
                continue;
            }

            $this->masked += $unread;
            $refused[$prefix.$path] = match (true) {
                $isHidden => "This form does not show [{$path}] for these answers, so it would not be saved; send the answer that shows it as well, or leave it out.",
                $field instanceof Hidden => "This form has no [{$path}] field an agent can fill.",
                default => "[{$path}] is disabled in this form, so it cannot be changed here; leave it out.",
            };
        }

        return $refused;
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
            $this->guarded += $one instanceof Hidden && $this->barsName($path) !== null ? [$name => true] : [];
            $secret ??= in_array($path, $this->accepted, true) || $this->runner->keptOut($this->withheld, $path) ? null : $reason;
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
        $items = $list->rawState($this->lists[$path])->getItems();
        // Filament leaves what a list is written with where the last item it
        // built is, so this is asked once that is none of the new ones.
        $fields = $this->runner->fieldsIn($list, $name);

        foreach ($items as $item) {
            $item->clearCachedChildSchemas();

            foreach (self::answerable($item, $item->getStatePath().'.') as $at => $field) {
                $within = self::name("{$name}.", (string) $at);
                $fields = $this->runner->beside($fields, $field instanceof Repeater || $field instanceof BlockList ? $this->listed($field, $within) : [$within => $field]);
            }
        }

        $list->rawState($now);

        return $fields;
    }

    protected static function isSecret(string $name, string $reason): string
    {
        return "[{$name}] is a secret this tool does not take, because {$reason}: an agent's answers pass through the company that runs it.";
    }

    /** What the settings call the field at a path, in the list named before it. */
    protected static function name(string $within, string $path): string
    {
        return $within.str_replace('\\.', '.', $path);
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
     * as a list, is never opened.
     *
     * @param  array<string, FormField>  $fields
     * @param  array<array-key, mixed>  $sent
     * @return array<array-key, mixed>
     */
    protected function opened(array $fields, array $sent, string $at = ''): array
    {
        $answers = [];

        foreach ($sent as $name => $value) {
            // A dot in a name is not a way into a group: what is withheld or
            // secret is looked for level by level.
            $path = $at.str_replace('.', '\\.', (string) $name);
            $group = ! isset($fields[$path]) || array_filter(array_keys($fields), fn (int|string $field): bool => str_starts_with((string) $field, "{$path}.")) !== [];

            if ($group && is_array($value) && ($value === [] || ! array_is_list($value))) {
                $answers += $this->opened($fields, $value, "{$path}.");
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
