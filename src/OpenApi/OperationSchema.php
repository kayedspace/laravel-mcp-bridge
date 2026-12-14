<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\OpenApi;

use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Schema\JsonSchemaReader;
use KayedSpace\McpBridge\Support\Keys;

/**
 * An OpenAPI operation's inputs as this package's field list.
 *
 * One reading for the two places an operation describes inputs: a tool of
 * the OpenAPI source, where the document is the whole schema, and a route
 * whose rules said nothing, where it is the fallback. Two readings would be
 * two answers to what one operation accepts.
 */
class OperationSchema
{
    /** The body media type an agent can send; anything else is not JSON. */
    public const JSON = 'application/json';

    public function __construct(protected JsonSchemaReader $schemas) {}

    /**
     * @param  list<array<string, mixed>>  $parameters  the operation's parameters, references resolved
     * @param  array<array-key, mixed>|null  $body  the JSON request body schema
     */
    public function read(array $parameters, ?array $body): InputSchema
    {
        $schema = InputSchema::empty();

        foreach ($parameters as $parameter) {
            $in = match ($parameter['in'] ?? null) {
                'path' => WireIn::Path,
                'query' => WireIn::Query,
                default => null,
            };

            $name = $parameter['name'] ?? null;

            if ($in === null || ! is_string($name) || $name === '') {
                continue;
            }

            $property = is_array($parameter['schema'] ?? null) ? $parameter['schema'] : ['type' => 'string'];

            if (! isset($property['description']) && is_string($parameter['description'] ?? null)) {
                $property['description'] = $parameter['description'];
            }

            // A path parameter is always required: the URL has a hole in it.
            $required = $in === WireIn::Path || ($parameter['required'] ?? false) === true;

            $schema = $schema->merge($this->schemas->read([
                'properties' => [$name => $property],
                'required' => $required ? [$name] : [],
            ], $in));
        }

        if ($body !== null) {
            $schema = $schema->merge($this->schemas->read(Keys::strings($body), WireIn::Body));
        }

        return $schema->sorted();
    }

    /**
     * The JSON body schema, or the reason the body cannot be sent: an agent
     * speaks JSON, so a form or a file upload is not a tool it can call.
     *
     * @param  array<string, mixed>  $operation
     * @return array{0: array<array-key, mixed>|null, 1: list<string>}
     */
    public function body(array $operation): array
    {
        $requestBody = $operation['requestBody'] ?? null;

        if (! is_array($requestBody)) {
            return [null, []];
        }

        $content = is_array($requestBody['content'] ?? null) ? $requestBody['content'] : [];
        $json = $content[self::JSON] ?? null;

        if (is_array($json)) {
            $schema = $json['schema'] ?? null;

            return [is_array($schema) ? $schema : null, []];
        }

        $offered = implode(', ', array_filter(array_keys($content), 'is_string'));

        return [null, ["the request body is not JSON (the document offers {$offered})"]];
    }

    /**
     * The operation's parameters that are well-formed enough to read.
     *
     * @param  array<string, mixed>  $operation
     * @return list<array<string, mixed>>
     */
    public function parameters(array $operation): array
    {
        $parameters = is_array($operation['parameters'] ?? null) ? $operation['parameters'] : [];

        /** @var list<array<string, mixed>> */
        return array_values(array_filter($parameters, 'is_array'));
    }
}
