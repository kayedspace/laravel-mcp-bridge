<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Server;

use Generator;
use Laravel\Mcp\Server\Methods\CallTool as BaseCallTool;
use Laravel\Mcp\Server\ServerContext;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\ToolInvoker;
use Laravel\Mcp\Transport\JsonRpcRequest;
use Laravel\Mcp\Transport\JsonRpcResponse;

/**
 * A call to a tool this caller cannot see, answered as a tool error the
 * agent reads, rather than laravel/mcp's protocol error, which most clients
 * show the model as a bare 400 it cannot act on.
 *
 * Hidden and nonexistent tools get the same words, because a different
 * answer for a tool that exists would tell anyone with a token which names
 * are worth asking for.
 */
class CallTool extends BaseCallTool
{
    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $name = $request->get('name');

        if (! is_string($name)) {
            return parent::handle($request, $context);
        }

        // Found here rather than by the parent, which would ask every tool
        // whether this caller may see it a second time.
        $tool = $context->tools()->first(fn (Tool $tool): bool => $tool->name() === $name);

        if ($tool instanceof Tool) {
            return (new ToolInvoker)->invoke($tool, $request);
        }

        return JsonRpcResponse::result($request->id, [
            'content' => [[
                'type' => 'text',
                'text' => "No tool named [{$name}] is available to you. List the tools to see what you can call.",
            ]],
            'isError' => true,
        ]);
    }
}
