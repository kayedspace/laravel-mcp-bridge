<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Data;

/**
 * A Filament resource read through one panel. The panel is part of where the
 * work lives, because its guard is who Filament asks and its id is what the
 * resource's own checks read as the current panel.
 *
 * @phpstan-type FilamentTargetArray array{type: 'filament', resource: class-string, panel: string, operation: string, preview?: list<string>, withhold?: list<string>}
 */
final readonly class FilamentTarget implements Target
{
    /**
     * @param  class-string  $resource
     * @param  list<string>  $preview  the fields a confirmation names beside the record's title, from the record or the arguments
     * @param  list<string>  $withhold  the fields the resource's attributes withhold, compiled in because a call reads no attributes
     */
    public function __construct(
        public string $resource,
        public string $panel,
        public string $operation,
        public array $preview = [],
        public array $withhold = [],
    ) {}

    public function type(): string
    {
        return 'filament';
    }

    public function describe(): string
    {
        return "{$this->resource}::{$this->operation} on the [{$this->panel}] panel";
    }

    /** @return FilamentTargetArray */
    public function toArray(): array
    {
        return [
            'type' => 'filament',
            'resource' => $this->resource,
            'panel' => $this->panel,
            'operation' => $this->operation,
        ] + ($this->preview === [] ? [] : ['preview' => $this->preview]) + ($this->withhold === [] ? [] : ['withhold' => $this->withhold]);
    }

    /** @param FilamentTargetArray $data */
    public static function fromArray(array $data): self
    {
        return new self(resource: $data['resource'], panel: $data['panel'], operation: $data['operation'], preview: $data['preview'] ?? [], withhold: $data['withhold'] ?? []);
    }
}
