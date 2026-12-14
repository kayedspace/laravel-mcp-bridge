<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Data;

/**
 * A Filament resource read through one panel. The panel is part of where the
 * work lives, because its guard is who Filament asks and its id is what the
 * resource's own checks read as the current panel.
 *
 * @phpstan-type FilamentTargetArray array{type: 'filament', resource: class-string, panel: string, operation: string}
 */
final readonly class FilamentTarget implements Target
{
    /** @param class-string $resource */
    public function __construct(
        public string $resource,
        public string $panel,
        public string $operation,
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
        ];
    }

    /** @param FilamentTargetArray $data */
    public static function fromArray(array $data): self
    {
        return new self(resource: $data['resource'], panel: $data['panel'], operation: $data['operation']);
    }
}
