<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Data;

/**
 * One Filament action on one record, run through the page that shows it.
 *
 * Apart from the resource's read target because an action lives on a page,
 * not on the resource: the page decides how the record is found and who may
 * open it, and `table` names the record actions of the resource's index
 * table rather than a page of its own. On a page that manages a record's
 * related records, the relation `table` names that page's table.
 *
 * @phpstan-type FilamentActionTargetArray array{type: 'filament_action', resource: class-string, panel: string, page: string, action: string, preview?: list<string>, relation?: string, withhold?: list<string>, withhold_input?: list<string>}
 */
final readonly class FilamentActionTarget implements Target
{
    /**
     * @param  class-string  $resource
     * @param  list<string>  $preview  the fields a confirmation names beside the record's title, from the record or the arguments
     * @param  string|null  $relation  the relationship whose relation manager, on the page, offers the action, or `table` for the table of a page that manages related records
     * @param  list<string>  $withhold  the fields the resource's attributes withhold, compiled in because a call reads no attributes
     * @param  list<string>  $withholdInput  the fields the attributes keep an agent from filling, for the same reason
     */
    public function __construct(
        public string $resource,
        public string $panel,
        public string $page,
        public string $action,
        public array $preview = [],
        public ?string $relation = null,
        public array $withhold = [],
        public array $withholdInput = [],
    ) {}

    /** Its key under `sources.filament.actions.<resource>`. */
    public function entry(): string
    {
        return implode(':', array_filter([$this->page, $this->relation, $this->action], fn (?string $part): bool => $part !== null));
    }

    public function type(): string
    {
        return 'filament_action';
    }

    public function describe(): string
    {
        $where = match ($this->relation) {
            null => '',
            'table' => ' table on the',
            default => " [{$this->relation}] relation manager on the",
        };

        return "the [{$this->action}] action on {$this->resource}'s{$where} [{$this->page}] page in the [{$this->panel}] panel";
    }

    /** @return FilamentActionTargetArray */
    public function toArray(): array
    {
        return [
            'type' => 'filament_action',
            'resource' => $this->resource,
            'panel' => $this->panel,
            'page' => $this->page,
            'action' => $this->action,
        ] + ($this->preview === [] ? [] : ['preview' => $this->preview]) + ($this->relation === null ? [] : ['relation' => $this->relation])
            + ($this->withhold === [] ? [] : ['withhold' => $this->withhold])
            + ($this->withholdInput === [] ? [] : ['withhold_input' => $this->withholdInput]);
    }

    /** @param FilamentActionTargetArray $data */
    public static function fromArray(array $data): self
    {
        return new self(resource: $data['resource'], panel: $data['panel'], page: $data['page'], action: $data['action'], preview: $data['preview'] ?? [], relation: $data['relation'] ?? null, withhold: $data['withhold'] ?? [], withholdInput: $data['withhold_input'] ?? []);
    }
}
