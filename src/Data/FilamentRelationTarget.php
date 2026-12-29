<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Data;

/**
 * The records one record is related to, listed through the relation manager
 * that shows them on its page, or through a page that manages them.
 *
 * Apart from the resource's own list, which it is easily taken for: a reader
 * that knew only the resource would answer every record of the owner's model
 * where these are one owner's. A type of its own is refused by such a reader
 * instead.
 *
 * @phpstan-type FilamentRelationTargetArray array{type: 'filament_relation', resource: class-string, panel: string, page: string, relation: string}
 */
final readonly class FilamentRelationTarget implements Target
{
    /**
     * @param  class-string  $resource  the owner's resource
     * @param  string  $relation  the relationship whose relation manager the page shows, or `table` for the table of a page that manages related records
     */
    public function __construct(
        public string $resource,
        public string $panel,
        public string $page,
        public string $relation,
    ) {}

    public function type(): string
    {
        return 'filament_relation';
    }

    public function describe(): string
    {
        $table = $this->relation === 'table' ? 'the table' : "the [{$this->relation}] relation manager";

        return "{$table} on {$this->resource}'s [{$this->page}] page in the [{$this->panel}] panel";
    }

    /** @return FilamentRelationTargetArray */
    public function toArray(): array
    {
        return [
            'type' => 'filament_relation',
            'resource' => $this->resource,
            'panel' => $this->panel,
            'page' => $this->page,
            'relation' => $this->relation,
        ];
    }

    /** @param FilamentRelationTargetArray $data */
    public static function fromArray(array $data): self
    {
        return new self(resource: $data['resource'], panel: $data['panel'], page: $data['page'], relation: $data['relation']);
    }
}
