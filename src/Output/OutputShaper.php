<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Output;

use Closure;
use Illuminate\Config\Repository;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Audit\Redactor;
use KayedSpace\McpBridge\Data\RouteTarget;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Data\ToolResult;

/**
 * Compacts a successful response into something worth spending an agent's
 * context on: the data envelope unwrapped, long lists and strings trimmed,
 * pagination kept, and redacted keys removed.
 */
class OutputShaper
{
    public function __construct(
        protected Redactor $redactor,
        protected Repository $config,
    ) {}

    public function shape(SourceResult $result, ToolDefinition $definition): ToolResult
    {
        if ($result->status === 204 || $result->payload === null) {
            return ToolResult::ok($this->emptySummary($definition));
        }

        if (! is_array($result->payload)) {
            return ToolResult::ok(
                is_scalar($result->payload) ? $this->truncate((string) $result->payload) : 'The call succeeded.',
            );
        }

        $answer = $this->plain($result->payload);
        $withheld = $this->withheld($definition);
        // Paging and meta are read from the answer as the agent may see it,
        // so withholding a key such as `meta` takes them along, and so does
        // `included` its records. The rows are flattened from the raw answer,
        // which a JSON:API reference needs.
        $envelope = $this->redactor->remove($answer, $withheld);
        $pagination = $this->pagination($envelope);
        $payload = $this->flatten(array_key_exists('included', $envelope) ? $answer : Arr::except($answer, 'included'));

        $maxItems = $definition->output->maxItems ?? $this->config->integer('mcp-bridge.output.max_items', 25);
        // A row's related records cost what the row costs, so they count
        // against the budget with it and are compacted like it.
        $related = fn (mixed $rows, bool &$truncated = false): mixed => $this->compact($this->included($payload, $rows, $withheld), $maxItems, $truncated);

        $shown = $this->select($this->redactor->remove($this->unwrap($payload), $withheld, 'data'), $definition);

        // What a form holds is meant to be sent back to it, where a list cut
        // short would take the rest out, and a null left out is a default.
        $trimmed = ($result->meta['whole'] ?? false) === true
            ? ['value' => $shown, 'count' => null, 'truncated' => false, 'nestedTruncated' => false]
            : $this->fit($this->trim($shown, $maxItems), $related);

        $structured = ['data' => $trimmed['value']];

        $nestedTruncated = $trimmed['nestedTruncated'];
        $included = $related($trimmed['value'], $nestedTruncated);

        if ($included !== []) {
            $structured['included'] = $included;
        }

        if ($pagination !== []) {
            $structured['pagination'] = $pagination;
        }

        $meta = $this->meta($envelope);

        if ($meta !== []) {
            $structured['meta'] = $meta;
        }

        // A source that ran and could not vouch for the outcome says what to
        // do about it, which matters more than how much it returned.
        $code = $result->meta['code'] ?? null;
        $message = $result->meta['message'] ?? null;
        $summary = is_string($code) && is_string($message) ? $message : $this->summary($definition, $trimmed, $pagination);

        if ($nestedTruncated) {
            $summary .= " Nested lists were limited to {$maxItems} items.";
        }

        return new ToolResult(
            text: $this->text($summary, $structured),
            structured: $this->config->boolean('mcp-bridge.output.structured', true) ? $structured : null,
            errorCode: is_string($code) ? $code : null,
            meta: $trimmed['truncated'] || $nestedTruncated ? ['truncated' => true] : [],
        );
    }

    /**
     * The answer as the JSON it becomes. An action answers with whatever it
     * likes, and a model, a collection or a data object inside an array is
     * opaque until it is encoded, which is after every key was looked at and
     * every list cut.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    protected function plain(array $payload): array
    {
        $opaque = false;

        array_walk_recursive($payload, function (mixed $value) use (&$opaque): void {
            $opaque = $opaque || is_object($value);
        });

        if (! $opaque) {
            return $payload;
        }

        $plain = json_decode((string) json_encode($payload, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION), true);

        return is_array($plain) ? $plain : [];
    }

    /**
     * The names this tool withholds besides `security.withhold`: its
     * `#[McpOutput(withhold:)]`, and on a route `sources.route.withhold` and
     * its own entry's, read when called as `security.withhold` is, so a
     * name added there holds before the manifest is cached again.
     *
     * @return list<string>
     */
    protected function withheld(ToolDefinition $definition): array
    {
        $names = $definition->output->withhold ?? [];

        if ($definition->target instanceof RouteTarget) {
            $entry = $this->config->array('mcp-bridge.routes', [])[$definition->target->routeName ?? ''] ?? null;

            $names = [
                ...$names,
                ...$this->config->array('mcp-bridge.sources.route.withhold', []),
                ...(is_array($entry) && is_array($entry['withhold'] ?? null) ? $entry['withhold'] : []),
            ];
        }

        return array_values(array_filter($names, 'is_string'));
    }

    /**
     * The summary, then the data as JSON.
     *
     * A client that reads only text content still gets the answer, which is
     * what the protocol asks of a tool that also sends structured content.
     * Without this, "Returned 3 of 3 items." was the whole of what such a
     * client saw, and turning `output.structured` off took the data away from
     * every client.
     *
     * @param  array<string, mixed>  $structured
     */
    protected function text(string $summary, array $structured): string
    {
        $json = json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $json === false ? $summary : $summary."\n".$json;
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    protected function unwrap(array $payload): array
    {
        // A JsonResource wraps in `data`; a collection wraps a list in it too.
        while (array_keys($payload) === ['data'] && is_array($payload['data'])) {
            $payload = $payload['data'];
        }

        // A document whose other members are only paging, links, related
        // records or a version: the rows are in `data`, and the rest is read
        // out separately. A JSON:API list with `included` and no `meta` used
        // to stay wrapped and be shaped as one record, out of reach of the
        // row limit and the token budget.
        if (is_array($payload['data'] ?? null)
            && array_diff(array_keys($payload), ['data', 'included', 'meta', 'links', 'jsonapi']) === []) {
            $payload = $payload['data'];
        }

        return $payload;
    }

    /**
     * The related records a JSON:API document sends beside its rows, kept
     * for the rows still shown. Unwrapping to `data` used to drop them, so a
     * row's relationships pointed at records the agent never received. Only
     * the referenced ones, so `included` shrinks with the rows the item limit
     * and the token budget leave, and is redacted like the rows.
     *
     * @param  array<array-key, mixed>  $payload
     * @param  list<string>  $withheld
     * @return list<mixed>
     */
    protected function included(array $payload, mixed $shown, array $withheld): array
    {
        $included = $payload['included'] ?? null;

        if (! is_array($included) || ! is_array($shown)) {
            return [];
        }

        $wanted = [];

        foreach (array_is_list($shown) ? $shown : [$shown] as $record) {
            $relationships = is_array($record) && is_array($record['relationships'] ?? null) ? $record['relationships'] : [];

            foreach ($relationships as $relationship) {
                $data = is_array($relationship) ? ($relationship['data'] ?? null) : null;

                foreach (is_array($data) && array_is_list($data) ? $data : [$data] as $reference) {
                    if (($key = $this->reference($reference)) !== null) {
                        $wanted[$key] = true;
                    }
                }
            }
        }

        return array_values($this->redactor->remove(array_values(array_filter(
            $included,
            fn (mixed $resource): bool => isset($wanted[$this->reference($resource) ?? '']),
        )), $withheld, 'included'));
    }

    /**
     * A JSON:API document in the shape every other answer has, with
     * `output.jsonapi` on: an agent reads `{id, title}` for a fraction of
     * what `{type, id, attributes: {title}, relationships, links}` costs, and
     * finds a related record where it is used rather than in a list beside.
     *
     * Flattened before the rest of the shaping, so `#[McpOutput]` fields name
     * attributes, and the row limit and the token budget count the inlined
     * records with the row that carries them. An included record's own
     * relationships stay ids, which is as deep as it goes.
     *
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    protected function flatten(array $payload): array
    {
        if (! $this->config->boolean('mcp-bridge.output.jsonapi', false) || ! is_array($payload['data'] ?? null)) {
            return $payload;
        }

        $included = [];

        foreach (is_array($payload['included'] ?? null) ? $payload['included'] : [] as $resource) {
            if (($key = $this->reference($resource)) !== null) {
                $included[$key] = $this->record($resource, []);
            }
        }

        $data = $payload['data'];
        $payload['data'] = array_is_list($data)
            ? array_map(fn (mixed $resource): mixed => $this->record($resource, $included), $data)
            : $this->record($data, $included);

        unset($payload['included']);

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $included  flattened records by `type:id`
     */
    protected function record(mixed $resource, array $included): mixed
    {
        if (! is_array($resource) || $this->reference($resource) === null) {
            return $resource;
        }

        $record = ['id' => $resource['id'], ...(is_array($resource['attributes'] ?? null) ? $resource['attributes'] : [])];

        foreach (is_array($resource['relationships'] ?? null) ? $resource['relationships'] : [] as $name => $relationship) {
            $data = is_array($relationship) ? ($relationship['data'] ?? null) : null;
            $related = fn (mixed $reference): mixed => $included[$this->reference($reference) ?? ''] ?? (is_array($reference) ? ($reference['id'] ?? null) : null);

            $record[$name] = is_array($data) && array_is_list($data) ? array_map($related, $data) : $related($data);
        }

        return $record;
    }

    /** `type:id` of a JSON:API resource or resource identifier. */
    protected function reference(mixed $resource): ?string
    {
        $type = is_array($resource) ? ($resource['type'] ?? null) : null;
        $id = is_array($resource) ? ($resource['id'] ?? null) : null;

        return is_string($type) && (is_string($id) || is_int($id)) ? "{$type}:{$id}" : null;
    }

    /**
     * @param  array<array-key, mixed>  $payload  already withheld and redacted
     * @return array<string, mixed>
     */
    protected function pagination(array $payload): array
    {
        $source = is_array($payload['meta'] ?? null) ? $payload['meta'] : $payload;

        $pagination = [];

        // Kept even while the rest of a paginator's noise is dropped.
        foreach (Pagination::keys() as $key) {
            $value = $source[$key] ?? null;

            if (is_scalar($value)) {
                $pagination[$key] = $value;
            }
        }

        return $pagination;
    }

    /**
     * Metadata the application attached on purpose, which is everything in
     * `meta` that is not paging.
     *
     * Unwrapping a response drops `meta` because a paginator's copy of it is
     * noise once the paging is read out of it. A JsonResource's
     * `->additional(['meta' => ...])` lands in the same key and is the
     * opposite: a developer deliberately saying something, and dropping it
     * silently loses the only part of the answer the code went out of its way
     * to add.
     *
     * @param  array<array-key, mixed>  $payload  already withheld and redacted
     * @return array<string, mixed>
     */
    protected function meta(array $payload): array
    {
        $meta = $payload['meta'] ?? null;

        if (! is_array($meta)) {
            return [];
        }

        $extra = [];

        foreach ($meta as $key => $value) {
            if (is_string($key) && ! in_array($key, Pagination::keys(), true)) {
                $extra[$key] = $value;
            }
        }

        return $extra;
    }

    /**
     * Keep only the fields #[McpOutput] asked for, on a record or on every
     * record of a list.
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    protected function select(array $data, ToolDefinition $definition): array
    {
        $fields = $definition->output->fields ?? [];

        if ($fields === []) {
            return $data;
        }

        if (! array_is_list($data)) {
            return Arr::only($data, $fields);
        }

        return array_map(
            fn (mixed $record): mixed => is_array($record) ? Arr::only($record, $fields) : $record,
            $data,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array{value: mixed, count: int|null, truncated: bool, nestedTruncated: bool}
     */
    protected function trim(array $data, int $maxItems): array
    {
        $isList = array_is_list($data);
        $count = $isList ? count($data) : null;
        $truncated = false;

        if ($isList && $count > $maxItems) {
            $data = array_slice($data, 0, $maxItems);
            $truncated = true;
        }

        $nestedTruncated = false;
        $value = $this->compact($data, $maxItems, $nestedTruncated);

        return ['value' => $value, 'count' => $count, 'truncated' => $truncated, 'nestedTruncated' => $nestedTruncated];
    }

    /**
     * Twenty-five rows within the item limit can still be far more context
     * than the answer is worth, because the limit counts rows and an agent
     * pays for bytes. A wide row is the case that gets away: the list looks
     * reasonable and fills the window.
     *
     * Only lists are cut. A single record over budget is returned whole,
     * since dropping half an object gives an agent something worse than a
     * large answer, which is a wrong one. Long strings inside it are already
     * capped by `max_string`.
     *
     * @param  array{value: mixed, count: int|null, truncated: bool, nestedTruncated: bool}  $trimmed
     * @param  Closure(mixed): mixed  $beside  what is sent beside the rows shown, counted with them
     * @return array{value: mixed, count: int|null, truncated: bool, nestedTruncated: bool}
     */
    protected function fit(array $trimmed, Closure $beside): array
    {
        $budget = $this->config->integer('mcp-bridge.output.token_budget', 8000);
        $value = $trimmed['value'];

        if ($budget <= 0 || ! is_array($value) || ! array_is_list($value)) {
            return $trimmed;
        }

        // One row always survives. An empty list where rows exist reads as
        // "there are none", which is a wrong answer rather than a large one,
        // and the agent would narrow its filter and ask again for nothing.
        //
        // ponytail: re-encodes per dropped row, which is fine while max_items
        // keeps the list short. Measure the encoded size once per row if that
        // limit is ever raised past a few hundred.
        while (count($value) > 1 && $this->tokens([$value, $beside($value)]) > $budget) {
            array_pop($value);
            $trimmed['truncated'] = true;
        }

        $trimmed['value'] = $value;

        return $trimmed;
    }

    /**
     * Four bytes to the token is the usual rough conversion. It does not need
     * to be exact: it decides when to stop filling an agent's context, and
     * being a little early costs a page while being late costs the window.
     */
    protected function tokens(mixed $value): int
    {
        return intdiv(strlen((string) json_encode($value)), 4);
    }

    protected function compact(mixed $value, int $maxItems, bool &$truncated): mixed
    {
        if (is_string($value)) {
            return $this->truncate($value);
        }

        if (! is_array($value)) {
            return $value;
        }

        if (array_is_list($value) && count($value) > $maxItems) {
            $value = array_slice($value, 0, $maxItems);
            $truncated = true;
        }

        // A null in a list holds a place: without it the list would have a
        // gap, which JSON sends as an object keyed by number.
        $dropNulls = ! array_is_list($value) && $this->config->boolean('mcp-bridge.output.drop_nulls', true);
        $out = [];

        foreach ($value as $key => $item) {
            if ($dropNulls && $item === null) {
                continue;
            }

            $out[$key] = $this->compact($item, $maxItems, $truncated);
        }

        return $out;
    }

    protected function truncate(string $value): string
    {
        return Str::limit($value, $this->config->integer('mcp-bridge.output.max_string', 2000));
    }

    /**
     * @param  array{value: mixed, count: int|null, truncated: bool}  $trimmed
     * @param  array<string, mixed>  $pagination
     */
    protected function summary(ToolDefinition $definition, array $trimmed, array $pagination): string
    {
        if ($trimmed['count'] === null) {
            return Str::headline($definition->name).' returned a record.';
        }

        $shown = is_array($trimmed['value']) ? count($trimmed['value']) : 0;
        $summary = "Returned {$shown} of {$trimmed['count']} items.";

        if (($pagination['has_more'] ?? false) === true || isset($pagination['next_cursor'])) {
            return $summary.' More pages are available.';
        }

        return $trimmed['truncated']
            ? $summary.' The list was trimmed; narrow it with filters or paging.'
            : $summary;
    }

    protected function emptySummary(ToolDefinition $definition): string
    {
        return $definition->safety->destructive
            ? Str::headline($definition->name).' completed.'
            : 'The call succeeded and returned no content.';
    }
}
