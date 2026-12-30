<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Server;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Security\ActorResolver;
use KayedSpace\McpBridge\Security\ScopeGate;
use KayedSpace\McpBridge\Server\Concerns\AsksTheGate;
use KayedSpace\McpBridge\Server\Concerns\NamesClient;
use KayedSpace\McpBridge\Uploads\UploadLinks;
use KayedSpace\McpBridge\Uploads\Uploads;
use KayedSpace\McpBridge\Uploads\UploadTrail;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

/**
 * Makes the link a person sends a file through, for a file an agent has not
 * got or could not read into its context.
 *
 * It exists only on servers whose tools accept a file, and answers only for
 * a tool this person sees: a link says what it is for.
 */
class RequestUploadTool extends Tool
{
    use AsksTheGate;
    use NamesClient;

    public const NAME = 'request_upload';

    public function __construct(
        protected UploadLinks $links,
        protected UploadTrail $trail,
        protected ManifestRepository $manifest,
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
        return self::NAME;
    }

    public function title(): string
    {
        return 'Request a file';
    }

    public function description(): string
    {
        return 'Make a link that takes one file, of any size the application accepts, for a tool input that asks for a file. '
            .'Give the link to the user to open, then call the tool with the upload_id once they say the file is sent.';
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
            'tool' => $schema->string()
                ->description('The name of the tool the file is for.')
                ->required(),
            'field' => $schema->string()
                ->description('The input of that tool that takes the file. It can be left out when only one does.'),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $actor = $this->actors->resolve($request->user());

        if ($actor === null) {
            return Response::error('Not authenticated. The connection needs to be re-authorised.');
        }

        $server = $this->keys->current();
        $turnedAway = $this->gate->turnedAway($this->name(), $this->source(), $server, $actor);

        if ($turnedAway !== null) {
            return Response::error($turnedAway->text);
        }

        $name = $request->get('tool');
        $tool = is_string($name) ? $this->tool($name, $server, $actor) : null;

        if ($tool === null) {
            // The same for one that is not there and one they cannot see.
            return Response::error(sprintf('No tool named [%s] that takes a file is available to you.', is_string($name) ? $name : ''));
        }

        $fields = Uploads::fields($tool->input);
        $field = $this->field($fields, $request->get('field'));

        if ($field === null) {
            return Response::error("Name the input of [{$tool->name}] the file is for: ".implode(', ', array_keys($fields)).'.');
        }

        try {
            $upload = $this->links->make($actor, $tool, $field->path);
            $url = $this->links->url($upload);
        } catch (Throwable $exception) {
            $this->exceptions->report($exception);

            $detail = $this->config->boolean('mcp-bridge.security.expose_error_details', false) ? ' '.$exception->getMessage() : '';

            return Response::error('The application failed to make a link.'.$detail);
        }

        $this->trail->record($this->name(), $server, $actor::class, $actor->getAuthIdentifier(), ['tool' => $tool->name, 'field' => $field->path], $this->clientName($request));

        $ends = $upload->expires_at?->toIso8601String();
        $accept = $this->links->accept($field);
        // A shell has nobody signed in to the application.
        $shell = is_string($this->config->get('mcp-bridge.uploads.link.guard'))
            ? ''
            : ' With a shell that has the file, send it with: curl -F "file=@<path>" "'.$url.'".';

        return Response::make(Response::text(
            "Give the user this link to send the file: {$url} It takes one file and ends at {$ends}.{$shell} "
            ."Once the file is sent, call [{$tool->name}] with [{$upload->id}] as [{$field->path}].",
        ))->withStructuredContent([
            'upload_id' => $upload->id,
            'url' => $url,
            'expires_at' => $ends,
            'max_bytes' => $this->links->bytes($field),
            ...($accept === [] ? [] : ['accept' => $accept]),
        ]);
    }

    protected function tool(string $name, string $server, Authenticatable $actor): ?ToolDefinition
    {
        $tool = $this->manifest->forServer($server)[$name] ?? null;

        return $tool !== null && Uploads::wanted($tool->input) && $this->gate->visible($tool, $actor) ? $tool : null;
    }

    /**
     * The input a name is for, whether a list is named as the schema has it
     * (`photos.*`), by itself or by the place of one item.
     *
     * @param  array<string, Field>  $fields
     */
    protected function field(array $fields, mixed $name): ?Field
    {
        if ($name === null || $name === '') {
            return count($fields) === 1 ? reset($fields) : null;
        }

        $plain = is_string($name) ? preg_replace('/\.\d+(?=\.|$)/', '', Field::unstarred($name)) : null;

        foreach ($fields as $field) {
            if (Field::unstarred($field->path) === $plain) {
                return $field;
            }
        }

        return null;
    }
}
