<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Concerns;

use Filament\Facades\Filament;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection as SupportCollection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The people an administrator's screens show: the panel guard's user model,
 * through its own query, global scopes included. One definition, so the
 * tokens, the connections and the activity of someone in another tenant
 * stay off all of them alike.
 *
 * Rows name their person by key rather than through a relation: a morph
 * relation would look for the person on the audit table's connection, and
 * Passport's is deprecated.
 */
trait ReadsOwners
{
    /** @var array<string, string>|null the person each key on screen names */
    protected ?array $people = null;

    /** @return Builder<Model> */
    protected function owners(): Builder
    {
        $guard = Filament::auth();
        $provider = method_exists($guard, 'getProvider') ? $guard->getProvider() : null;
        $model = $provider instanceof EloquentUserProvider ? $provider->getModel() : null;

        if ($model === null) {
            throw new RuntimeException('Reading other people\'s tokens and activity needs an Eloquent user provider on the panel guard.');
        }

        /** @var Builder<Model> */
        return $model::query();
    }

    /**
     * The people the rows on screen name in `$column`, by key, in one query
     * rather than one per row.
     *
     * @return array<string, string>
     */
    protected function people(string $column): array
    {
        if ($this->people !== null) {
            return $this->people;
        }

        $this->people = [];

        foreach ($this->owners()->whereKey($this->shown()->pluck($column)->filter()->all())->get() as $owner) {
            $this->people[$this->key($owner->getKey())] = $this->label($owner);
        }

        return $this->people;
    }

    /** @return Collection<int, Model> */
    protected function shown(): Collection
    {
        $records = $this->getTableRecords();
        $items = $records instanceof SupportCollection ? $records->all() : $records->items();

        return new Collection(array_values(array_filter($items, fn (mixed $item): bool => $item instanceof Model)));
    }

    /**
     * Owners whose key is the text exactly, or whose email or name holds
     * it, fifty at most. A key is compared only when the text could be one,
     * so a word never reaches a uuid or integer column, which PostgreSQL
     * refuses to compare with text.
     *
     * @param  Builder<Model>  $owners
     * @return array<string, string>
     */
    protected function ownersMatching(string $search, Builder $owners): array
    {
        $model = $owners->getModel();
        $schema = $model->getConnection()->getSchemaBuilder();
        $columns = array_values(array_filter(['email', 'name'], fn (string $column): bool => $schema->hasColumn($model->getTable(), $column)));
        $byKey = $this->couldBeKey(trim($search), $model);

        if (trim($search) === '' || (! $byKey && $columns === [])) {
            return [];
        }

        $owners->where(function (Builder $query) use ($search, $model, $columns, $byKey): void {
            if ($byKey) {
                $query->orWhere($model->getQualifiedKeyName(), trim($search));
            }

            foreach ($columns as $column) {
                $query->orWhereLike($model->qualifyColumn($column), '%'.trim($search).'%');
            }
        });

        $options = [];

        foreach ($owners->limit(50)->get() as $owner) {
            $key = $owner->getKey();

            if (is_int($key) || is_string($key)) {
                $options[(string) $key] = $this->label($owner);
            }
        }

        return $options;
    }

    /**
     * The owner a key names, among `$owners`.
     *
     * @param  Builder<Model>  $owners
     */
    protected function ownerKeyed(mixed $key, Builder $owners): ?Model
    {
        if (! is_int($key) && ! is_string($key)) {
            return null;
        }

        return $this->couldBeKey((string) $key, $owners->getModel()) ? $owners->whereKey($key)->first() : null;
    }

    protected function couldBeKey(string $value, Model $model): bool
    {
        $traits = class_uses_recursive($model);

        return match (true) {
            in_array(HasUlids::class, $traits, true) => Str::isUlid($value),
            in_array(HasUuids::class, $traits, true) => Str::isUuid($value),
            $model->getKeyType() === 'int' => ctype_digit($value),
            default => $this->fitsKeyColumn($value, $model),
        };
    }

    /**
     * For a key a model only calls a string, which says nothing of its form:
     * a staff number, a uuid without Laravel's trait, or a number too long
     * for a script. The column's own type decides what it can be compared
     * with, and one not known here takes a uuid alone.
     */
    protected function fitsKeyColumn(string $value, Model $model): bool
    {
        $columns = $model->getConnection()->getSchemaBuilder()->getColumns($model->getTable());
        $type = strtolower(Arr::first($columns, fn (array $column): bool => $column['name'] === $model->getKeyName())['type_name'] ?? '');

        return match (true) {
            str_contains($type, 'char'), str_contains($type, 'text') => $value !== '',
            str_contains($type, 'int') => ctype_digit($value),
            default => Str::isUuid($value),
        };
    }

    protected function key(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    protected function label(mixed $owner): string
    {
        if (! $owner instanceof Model) {
            return __('mcp-bridge::filament.owners.deleted');
        }

        $name = $owner->getAttribute('email') ?? $owner->getAttribute('name');
        $key = $owner->getKey();

        return match (true) {
            is_string($name) => $name,
            is_string($key), is_int($key) => class_basename($owner)." {$key}",
            default => class_basename($owner),
        };
    }
}
