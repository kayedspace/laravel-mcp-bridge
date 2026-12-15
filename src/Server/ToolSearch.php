<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Server;

use Illuminate\Support\Collection;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\ToolSearch as BaseToolSearch;

/**
 * laravel/mcp's search catalog, answering a name the caller cannot call as
 * a direct call does. Its own answer says "is not available" for a hidden
 * tool and "was not found in the catalog" for a name that does not exist,
 * which tells a token which names are real; and it writes no trail.
 */
class ToolSearch extends BaseToolSearch
{
    /**
     * @param  Collection<int, Tool>  $tools
     * @param  array<string, mixed>  $arguments
     * @return array{notifications: array<int, Response>, result: array<string, mixed>}
     */
    protected function invokeTool(Collection $tools, string $name, array $arguments, Request $parentRequest, int $index): array
    {
        $tool = $tools->first(fn (Tool $tool): bool => $tool->name() === $name);

        if ($tool instanceof Tool && $tool->eligibleForRegistration()) {
            return parent::invokeTool($tools, $name, $arguments, $parentRequest, $index);
        }

        $request = new Request($arguments, meta: $parentRequest->meta());

        return ['notifications' => [], 'result' => $this->failedResult(CallTool::refuse($name, $request))];
    }
}
