<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Http;

class ParcelController
{
    /** @return array{data: array<string, mixed>} */
    public function __invoke(ParcelRequest $request): array
    {
        return ['data' => $request->validated()];
    }
}
