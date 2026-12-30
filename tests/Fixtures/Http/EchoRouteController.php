<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Http;

use Illuminate\Http\Request;

/** Says which route ran, and with what. */
class EchoRouteController
{
    /** @return array{data: array{ran: string|null, with: array<string, mixed>}} */
    public function __invoke(Request $request): array
    {
        return ['data' => ['ran' => $request->route()?->getName(), 'with' => $request->route()?->parameters() ?? []]];
    }
}
