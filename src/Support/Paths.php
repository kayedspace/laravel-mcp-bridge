<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Support;

/**
 * Values set and removed by a field's path, where a `*` is each item of a
 * list.
 *
 * `Arr::set()` and `Arr::forget()` take a `*` for a key of that name: one
 * adds an item called `*` beside the real ones, the other removes nothing.
 */
final readonly class Paths
{
    /**
     * A `*` reaches the items that are there and makes none.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function set(array $values, string $path, mixed $value): array
    {
        return self::walk($values, explode('.', $path), fn (array $at, int|string $key): array => [$key => $value] + $at, make: true);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public static function forget(array $values, string $path): array
    {
        return self::walk($values, explode('.', $path), fn (array $at, int|string $key): array => array_diff_key($at, [$key => true]), make: false);
    }

    /**
     * Whether anything is there at a path, in any of a list's items.
     *
     * @param  array<array-key, mixed>  $values
     */
    public static function has(array $values, string $path): bool
    {
        return $values !== self::forget($values, $path);
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @param  list<string>  $segments
     * @param  callable(array<array-key, mixed>, int|string): array<array-key, mixed>  $change  what becomes of the array the path's last key is in
     * @return array<array-key, mixed>
     */
    protected static function walk(array $values, array $segments, callable $change, bool $make): array
    {
        $name = array_shift($segments);

        foreach ($name === '*' ? array_keys($values) : [(string) $name] as $key) {
            if ($segments === []) {
                $values = $change($values, $key);
            } elseif (is_array($values[$key] ?? null)) {
                $values[$key] = self::walk($values[$key], $segments, $change, $make);
            } elseif ($make && ! isset($values[$key]) && ! in_array('*', $segments, true)) {
                $values[$key] = self::walk([], $segments, $change, $make);
            }
        }

        return $values;
    }
}
