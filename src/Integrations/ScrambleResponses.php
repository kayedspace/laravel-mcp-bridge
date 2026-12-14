<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Integrations;

use Illuminate\Config\Repository;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\RouteTarget;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Schema\JsonSchemaReader;

/**
 * What a route answers, as dedoc/scramble infers it.
 *
 * A tool's output schema names the keys of a record and nothing more,
 * because reading an API Resource's `toArray()` to learn their types is a
 * type inference engine's job. Scramble is one, and an application that
 * publishes OpenAPI with it has already paid for that inference; this reads
 * the response it inferred and types the tool's `data` from it.
 *
 * Opt-in, because it runs Scramble's generator over every documented route
 * the first time a manifest compiles in a process, which is seconds on a
 * large application and a cost every test that compiles would pay.
 */
class ScrambleResponses
{
    public function __construct(
        protected ScrambleDocument $scramble,
        protected JsonSchemaReader $schemas,
        protected Repository $config,
    ) {}

    /** The record schema a route answers with, or null when nothing is certain. */
    public function read(ToolCandidate $candidate): ?InputSchema
    {
        $target = $candidate->target;

        if (! $target instanceof RouteTarget || ! $this->enabled()) {
            return null;
        }

        $operation = $this->scramble->operation($target->method, $target->uri);

        if ($operation === null) {
            return null;
        }

        $record = $this->record($operation);

        if ($record === null) {
            return null;
        }

        $schema = $this->schemas->read($record, WireIn::Body);

        return $schema->fields === [] ? null : $schema;
    }

    protected function enabled(): bool
    {
        return ScrambleDocument::installed()
            && $this->config->boolean('mcp-bridge.integrations.scramble.enabled', true)
            && $this->config->boolean('mcp-bridge.integrations.scramble.responses', false);
    }

    /**
     * The record a successful response carries: the first 2xx response's
     * JSON schema, with a `data` envelope unwrapped and a list reduced to its
     * member, because the shaper does the same to the response itself.
     *
     * @param  array<array-key, mixed>  $operation
     * @return array<string, mixed>|null
     */
    protected function record(array $operation): ?array
    {
        $responses = $operation['responses'] ?? null;

        if (! is_array($responses)) {
            return null;
        }

        foreach ($responses as $status => $response) {
            if (! is_array($response) || (int) $status < 200 || (int) $status > 299) {
                continue;
            }

            $content = $response['content'] ?? null;
            $json = is_array($content) ? ($content['application/json'] ?? null) : null;
            $schema = is_array($json) ? ($json['schema'] ?? null) : null;

            if (! is_array($schema)) {
                continue;
            }

            $properties = $schema['properties'] ?? null;
            $data = is_array($properties) ? ($properties['data'] ?? null) : null;

            if (is_array($data)) {
                $schema = $data;
            }

            if (($schema['type'] ?? null) === 'array' && is_array($schema['items'] ?? null)) {
                $schema = $schema['items'];
            }

            if (! is_array($schema['properties'] ?? null)) {
                return null;
            }

            /** @var array<string, mixed> $schema */
            return $schema;
        }

        return null;
    }
}
