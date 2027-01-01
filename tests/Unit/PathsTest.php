<?php

declare(strict_types=1);

use KayedSpace\McpBridge\Support\Paths;

it('sets a value at a path, in each item of a list that is there', function (string $path, array $expected): void {
    $values = ['meta' => ['label' => 'a'], 'lines' => [['name' => 'x'], ['name' => 'y', 'owner' => 9]], 'title' => 'T', 'empty' => []];

    expect(Paths::set($values, $path, 1))->toEqual([...$values, ...$expected]);
})->with([
    'at the top' => ['title', ['title' => 1]],
    'in a group' => ['meta.owner', ['meta' => ['label' => 'a', 'owner' => 1]]],
    'in a group that was left out' => ['who.owner', ['who' => ['owner' => 1]]],
    'in each item' => ['lines.*.owner', ['lines' => [['name' => 'x', 'owner' => 1], ['name' => 'y', 'owner' => 1]]]],
    'each item itself' => ['lines.*', ['lines' => [1, 1]]],
    'in no item' => ['empty.*.owner', []],
    'in a list that was left out' => ['none.*.owner', []],
    'inside a text' => ['title.owner', []],
]);

it('removes what is at a path, and knows whether anything is', function (string $path, bool $has, array $expected): void {
    $values = ['meta' => ['label' => 'a', 'owner' => null], 'lines' => [['name' => 'x'], ['name' => 'y', 'owner' => 9]]];

    expect(Paths::has($values, $path))->toBe($has)
        ->and(Paths::forget($values, $path))->toBe([...$values, ...$expected]);
})->with([
    'in a group' => ['meta.owner', true, ['meta' => ['label' => 'a']]],
    'in one of the items' => ['lines.*.owner', true, ['lines' => [['name' => 'x'], ['name' => 'y']]]],
    'nowhere' => ['lines.*.price', false, []],
    'inside a text' => ['meta.label.x', false, []],
]);
