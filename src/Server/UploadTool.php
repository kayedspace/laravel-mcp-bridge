<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Server;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use KayedSpace\McpBridge\Exceptions\UploadRefused;
use KayedSpace\McpBridge\Security\ActorResolver;
use KayedSpace\McpBridge\Security\ScopeGate;
use KayedSpace\McpBridge\Server\Concerns\AsksTheGate;
use KayedSpace\McpBridge\Server\Concerns\NamesClient;
use KayedSpace\McpBridge\Uploads\UploadStore;
use KayedSpace\McpBridge\Uploads\UploadTrail;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * The first half of an upload: the agent sends a file once and gets an id to
 * pass to whichever tool wants it.
 *
 * It exists only on servers whose tools actually accept a file, because a
 * tool an agent can see is a tool it will eventually try.
 */
class UploadTool extends Tool
{
    use AsksTheGate;
    use NamesClient;

    public function __construct(
        protected UploadStore $uploads,
        protected UploadTrail $trail,
        protected ServerKeyResolver $keys,
        protected ActorResolver $actors,
        protected ScopeGate $gate,
        protected Repository $config,
        protected ExceptionHandler $exceptions,
    ) {}

    protected function source(): string
    {
        return 'upload';
    }

    public function name(): string
    {
        return 'upload_file';
    }

    public function title(): string
    {
        return 'Upload a file';
    }

    public function description(): string
    {
        return 'Store a file and get an id for it. Pass that id to any tool input that asks for a file, '
            .'instead of sending the file itself.';
    }

    /** @return array<string, mixed> */
    public function annotations(): array
    {
        return [
            'readOnlyHint' => false,
            'destructiveHint' => false,
            'idempotentHint' => false,
            'openWorldHint' => false,
        ];
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()
                ->description('The file name, including its extension.')
                ->required(),
            'contents' => $schema->string()
                ->description('The file itself, base64 encoded.')
                ->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        // Resolved the same way a tool call resolves it. Staging as the
        // token holder while the call that claims the file runs as a service
        // account means the claim never matches and the upload silently
        // never arrives.
        $actor = $this->actors->resolve($request->user());

        if ($actor === null) {
            return Response::error('Not authenticated. The connection needs to be re-authorised.');
        }

        $turnedAway = $this->gate->turnedAway($this->name(), $this->source(), $this->keys->current(), $actor);

        if ($turnedAway !== null) {
            return Response::error($turnedAway->text);
        }

        $name = $request->get('name');
        $contents = $request->get('contents');

        if (! is_string($name) || $name === '' || ! is_string($contents) || $contents === '') {
            return Response::error('Both [name] and [contents] are needed.');
        }

        try {
            $upload = $this->uploads->stage($name, $contents, $actor, $this->keys->current());
        } catch (UploadRefused $exception) {
            return Response::error($exception->getMessage());
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            $detail = $this->config->boolean('mcp-bridge.security.expose_error_details', false) ? ' '.$exception->getMessage() : '';

            return Response::error('The application failed to store the file.'.$detail);
        }

        // The server this tool was added to, not a guess: it is attached to
        // whichever servers accept a file.
        $this->trail->record($this->name(), $this->keys->current(), $actor::class, $actor->getAuthIdentifier(), ['name' => $upload->name, 'size' => $upload->size], $this->clientName($request));

        return Response::make(Response::text(
            "Stored [{$upload->name}] as upload [{$upload->id}]. Pass that id as the file input.",
        ))->withStructuredContent([
            'upload_id' => $upload->id,
            'name' => $upload->name,
            'size' => $upload->size,
            'expires_at' => $upload->expires_at?->toIso8601String(),
        ]);
    }
}
