<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Data;

use Filament\Forms\Components\Field as FormField;

/**
 * An item a list of a Filament form had before a call. A list is sent whole
 * and its items carry no key an agent could name, so which one an item sent is
 * can be told only by what is in it.
 */
final readonly class FilamentItem
{
    /**
     * @param  string|null  $type  a Builder's block, or null for an item of a Repeater
     * @param  array<array-key, mixed>  $data  what it held
     * @param  array<string, FormField>  $fields  those a person fills, and those nobody does and the form saves, by path
     * @param  array<string, mixed>  $closed  what no agent fills
     * @param  list<string>  $opened  the paths of that which an answer outside the list has opened
     * @param  array<string, mixed>  $own  what of it is this item's own: other than a new item starts with
     * @param  array<array-key, mixed>  $blank  what a new item starts with
     * @param  array<string, list<self>>  $lists  the items of each list in it, one that is closed included
     */
    public function __construct(
        public ?string $type,
        public array $data,
        public array $fields,
        public array $closed,
        public array $opened,
        public array $own,
        public array $blank,
        public array $lists,
    ) {}
}
