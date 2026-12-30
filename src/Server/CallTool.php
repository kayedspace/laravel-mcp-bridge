<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Server;

use Generator;
use Illuminate\Container\Container;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Security\ActorResolver;
use KayedSpace\McpBridge\Server\Concerns\NamesClient;
use Laravel\Mcp\Request;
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
 * are worth asking for. Both are audited, through ToolRunner::refuseUnknown(),
 * which the search catalog's execute_tools goes through too.
 */
class CallTool extends BaseCallTool
{
    use NamesClient;

    public function handle(JsonRpcRequest $request, ServerContext $context): Generator|JsonRpcResponse
    {
        $name = $request->get('name');

        if (! is_string($name)) {
            return parent::handle($request, $context);
        }

        // The server leaves only the tool of this name in the context, and
        // the context keeps it only for a caller who may see it.
        $tool = $context->tools()->first(fn (Tool $tool): bool => $tool->name() === $name);

        if ($tool instanceof Tool) {
            return (new ToolInvoker)->invoke($tool, $request);
        }

        $call = $request->toRequest();
        $refusal = self::refuse($name, $call);

        return JsonRpcResponse::result($request->id, [
            'content' => [['type' => 'text', 'text' => $refusal]],
            'isError' => true,
        ]);
    }

    /** The words for a name this caller cannot call, written to the trail as they are answered. */
    public static function refuse(string $name, Request $request): string
    {
        $container = Container::getInstance();
        $arguments = $request->all();

        return (string) $container->make(ToolRunner::class)->refuseUnknown(
            $name,
            $container->make(ServerKeyResolver::class)->current(),
            $container->make(ActorResolver::class)->resolve($request->user()),
            $arguments,
            (new self)->clientName($request),
        )->text;
    }
}
