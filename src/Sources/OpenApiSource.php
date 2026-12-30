<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Sources;

use Illuminate\Config\Repository;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Contracts\Source;
use KayedSpace\McpBridge\Data\Declared;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\OpenApiTarget;
use KayedSpace\McpBridge\Data\Refusal;
use KayedSpace\McpBridge\Data\Safety;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Discovery\ToolNamer;
use KayedSpace\McpBridge\Execution\OpenApiExecutor;
use KayedSpace\McpBridge\OpenApi\OpenApiDocuments;
use KayedSpace\McpBridge\OpenApi\OperationSchema;

/**
 * The operations of an OpenAPI document as tools, for an API this
 * application reaches rather than serves.
 *
 * The document is already a declaration, so nothing is inferred: its
 * parameters and request body are the schema, its operationId is the name,
 * and its summary is the description. What this package adds is the same
 * thing it adds to a remote server: one endpoint and one token for the
 * agent, with the authority this application's configuration grants and
 * the API's own credential never leaving the server.
 */
class OpenApiSource implements Source
{
    public function __construct(
        protected OpenApiDocuments $documents,
        protected ToolNamer $namer,
        protected OperationSchema $operations,
        protected OpenApiExecutor $executor,
        protected Repository $config,
    ) {}

    public function key(): string
    {
        return 'openapi';
    }

    public function discover(): iterable
    {
        $candidates = [];

        foreach ($this->documents->configured() as $key => $settings) {
            $document = $this->documents->load($key);

            if ($document === null) {
                continue;
            }

            foreach ($document->operations() as $operation) {
                $candidate = $this->candidate($key, $settings, $operation);

                if ($candidate !== null) {
                    $candidates[$candidate->id] = $candidate;
                }
            }
        }

        ksort($candidates);

        return array_values($candidates);
    }

    public function schema(ToolCandidate $candidate): InputSchema
    {
        $body = $candidate->meta['body'] ?? null;

        return $this->operations->read($this->parameters($candidate), is_array($body) ? $body : null);
    }

    public function validate(ToolCandidate $candidate): array
    {
        $unsupported = $candidate->meta['unsupported'] ?? [];

        return is_array($unsupported) && $unsupported !== []
            ? [Refusal::unbuildable($candidate->id, array_values(array_filter($unsupported, 'is_string')))]
            : [];
    }

    public function execute(ToolCall $call): SourceResult
    {
        return $this->executor->execute($call);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @param  array{method: string, path: string, operation: array<string, mixed>}  $operation
     */
    protected function candidate(string $document, array $settings, array $operation): ?ToolCandidate
    {
        $details = $operation['operation'];
        $operationId = is_string($details['operationId'] ?? null) ? $details['operationId'] : null;
        $method = $operation['method'];
        $path = $operation['path'];

        if (! $this->allowed($settings, $operationId, "{$method} {$path}")) {
            return null;
        }

        [$body, $unsupported] = $this->operations->body($details);

        return new ToolCandidate(
            source: $this->key(),
            id: "openapi:{$document}:{$method} {$path}",
            target: new OpenApiTarget($document, $method, $path),
            suggestedName: $this->name($document, $settings, $method, $path, $operationId),
            title: is_string($details['summary'] ?? null) ? $details['summary'] : null,
            description: $this->describe($document, $details, $method, $path),
            groups: [$document],
            safety: Safety::fromHttpMethod($method),
            declarations: [],
            meta: [
                'opted_in' => true,
                'ignored' => false,
                'document' => $document,
                'operation_id' => $operationId,
                'parameters' => $this->operations->parameters($details),
                'body' => $body,
                'unsupported' => $unsupported,
            ],
            consequence: $method === 'DELETE' ? ToolCandidate::DELETES : null,
            declared: new Declared(
                scopes: $this->strings($settings['scopes'] ?? null),
                abilities: $this->strings($settings['abilities'] ?? null),
            ),
        );
    }

    /** @param array<string, mixed> $settings */
    protected function name(string $document, array $settings, string $method, string $path, ?string $operationId): string
    {
        $name = $this->namer->forOperation($method, $path, $operationId);
        $prefix = $settings['prefix'] ?? $document;

        // Prefixed by default, as a remote server's tools are: two documents
        // each with a listInvoices is the normal case, not the exception.
        return is_string($prefix) && $prefix !== ''
            ? Str::snake($prefix).'_'.$name
            : $name;
    }

    /** @param array<string, mixed> $details */
    protected function describe(string $document, array $details, string $method, string $path): string
    {
        $own = $details['description'] ?? $details['summary'] ?? null;
        $text = is_string($own) && $own !== '' ? $own : "{$method} {$path}";

        return rtrim(Str::limit($text, 1000, ''), '. ').". Calls the [{$document}] API.";
    }

    /**
     * `only` is an allowlist of operationIds or `METHOD /path` entries: `*`,
     * or leaving it out, exposes every operation, and an empty list exposes
     * none. `except` then removes from whatever `only` allowed, `*` all of it.
     *
     * @param  array<string, mixed>  $settings
     */
    protected function allowed(array $settings, ?string $operationId, string $signature): bool
    {
        $only = array_key_exists('only', $settings) ? $this->strings($settings['only']) : ['*'];
        $except = $this->strings($settings['except'] ?? null);
        $names = array_values(array_filter([$operationId, $signature]));

        if (! in_array('*', $only, true) && array_intersect($names, $only) === []) {
            return false;
        }

        return array_intersect(['*', ...$names], $except) === [];
    }

    /** @return list<array<string, mixed>> */
    protected function parameters(ToolCandidate $candidate): array
    {
        $parameters = $candidate->meta['parameters'] ?? [];

        /** @var list<array<string, mixed>> */
        return is_array($parameters) ? array_values(array_filter($parameters, 'is_array')) : [];
    }

    /** @return list<string> */
    protected function strings(mixed $value): array
    {
        return is_array($value)
            ? array_values(array_filter($value, 'is_string'))
            : [];
    }
}
