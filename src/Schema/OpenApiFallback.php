<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Schema;

use Illuminate\Config\Repository;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Integrations\ScrambleDocument;
use KayedSpace\McpBridge\OpenApi\OpenApiDocuments;
use KayedSpace\McpBridge\OpenApi\OperationSchema;

/**
 * The inputs of a route whose rules said nothing, read from the OpenAPI
 * document `schema.openapi` names.
 *
 * An action that validates with `$request->validate()` inline, or whose
 * FormRequest cannot be read without a live request, leaves the rules layer
 * empty, and an agent is then refused for every field it sends. An
 * application that publishes a document has already described those inputs;
 * this reads them from there instead of from nowhere. The document and the
 * operation reader are the ones the OpenAPI source uses; what this adds is
 * finding the operation a route serves, and saying where each field came
 * from.
 */
class OpenApiFallback
{
    public const SCRAMBLE = 'scramble';

    public function __construct(
        protected OpenApiDocuments $documents,
        protected ScrambleDocument $scramble,
        protected OperationSchema $operations,
        protected Repository $config,
    ) {}

    /** The configured document: `scramble`, a file path or URL, or null for none. */
    public function setting(): ?string
    {
        $setting = $this->config->get('mcp-bridge.schema.openapi');

        return is_string($setting) && $setting !== '' ? $setting : null;
    }

    /**
     * The operation's query parameters and request body, each field marked
     * as coming from the document. Path parameters are left out: the route's
     * own URI already maps them, and the document's name for one may not be
     * the route's.
     */
    public function forRoute(string $method, string $uri): InputSchema
    {
        $setting = $this->setting();

        if ($setting === null) {
            return InputSchema::empty();
        }

        $operation = $setting === self::SCRAMBLE
            ? $this->scramble->operation($method, $uri)
            : $this->documents->fromSpec($setting)?->operationFor($method, $uri);

        if ($operation === null) {
            return InputSchema::empty();
        }

        /** @var array<string, mixed> $operation */
        $parameters = array_values(array_filter(
            $this->operations->parameters($operation),
            fn (array $parameter): bool => ($parameter['in'] ?? null) !== 'path',
        ));

        [$body] = $this->operations->body($operation);

        $origin = 'openapi:'.($setting === self::SCRAMBLE ? self::SCRAMBLE : basename($setting));

        return new InputSchema(array_map(
            fn (Field $field): Field => $field->with(origin: [$origin]),
            $this->operations->read($parameters, $body)->fields,
        ));
    }

    /**
     * Why the configured document cannot be read, or null when it can or
     * none is configured. For the doctor: a fallback that silently reads
     * nothing looks exactly like routes that take no input.
     */
    public function problem(): ?string
    {
        $setting = $this->setting();

        if ($setting === null) {
            return null;
        }

        if ($setting === self::SCRAMBLE) {
            if (! ScrambleDocument::installed()) {
                return 'install dedoc/scramble, or point schema.openapi at a document file';
            }

            return $this->scramble->document() === null
                ? 'Scramble could not generate its document; run its export to see why'
                : null;
        }

        return $this->documents->fromSpec($setting) === null
            ? "[{$setting}] in schema.openapi cannot be read as an OpenAPI document"
            : null;
    }
}
