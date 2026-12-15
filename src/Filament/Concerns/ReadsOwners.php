<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Filament\Concerns;

use Filament\Facades\Filament;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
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
