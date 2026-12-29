<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Schema;

use KayedSpace\McpBridge\Data\Field;

/**
 * One node while a dotted field list is being folded back into a tree, so
 * that `filter.title` becomes a `filter` object and `tags.*` describes a
 * collection's member type.
 */
final class SchemaNode
{
    public ?Field $field = null;

    /** @var array<string, self> */
    public array $children = [];

    public function child(string $segment): self
    {
        return $this->children[$segment] ??= new self;
    }

    public function isLeaf(): bool
    {
        return $this->children === [];
    }

    public function isWildcardOnly(): bool
    {
        return array_keys($this->children) === ['*'];
    }
}
