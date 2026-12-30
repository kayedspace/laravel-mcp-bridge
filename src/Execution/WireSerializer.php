<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Execution;

use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\RouteTarget;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Uploads\Uploads;

/**
 * Turns an agent's arguments back into the shape the code behind a tool
 * expects: a query array, a JSON body, or console parameters.
 *
 * The field's dot path is the destination path, so `filter.status` becomes
 * `filter[status]=published`, which is what Spatie parses back. A wire
 * delimiter joins a list into one value, so `sort` leaves as
 * `sort=-created_at,title` rather than `sort[0]=`.
 *
 * Shared because the route executor and the model executor have to agree
 * exactly: a model list tool reaches the same query applier a route list tool
 * does, and a difference here would be a difference an agent could see.
 */
class WireSerializer
{
    /**
     * @return array<array-key, mixed>
     */
    public function query(ToolCall $call): array
    {
        return $this->collect($call, WireIn::Query);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function body(ToolCall $call): array
    {
        return $this->collect($call, WireIn::Body);
    }

    /**
     * A URI template with its path parameters filled in, and the optional
     * segments the agent did not supply dropped. pathErrors() is asked
     * first, so nothing required is left in it.
     */
    public function path(string $template, ToolCall $call): string
    {
        foreach ($this->pathValues($call) as $name => $value) {
            $template = str_replace(['{'.$name.'}', '{'.$name.'?}'], rawurlencode($value), $template);
        }

        return (string) preg_replace('#/?\{[^}]+\?\}#', '', $template);
    }

    /**
     * What is wrong with the values the path needs, by field, so a request
     * for another address is never made.
     *
     * A value left out would be sent as the hole itself, `{order}`, which a
     * parameter typed as text accepts, and an empty one is the address of
     * the list. A segment of dots walks up: an HTTP client resolves it
     * before it sends, and a proxy that decodes the path does for one with
     * an encoded slash, so `/orders/../status` is `/status`, asked with this
     * application's own token.
     *
     * @return array<string, list<string>>
     */
    public function pathErrors(string $template, ToolCall $call): array
    {
        $values = $this->pathValues($call);
        $errors = [];

        preg_match_all('/\{([^}?]+)\}/', $template, $required);

        foreach ($required[1] as $name) {
            if (($values[$name] ?? '') === '') {
                $errors[$name] = ["[{$name}] is required."];
            }
        }

        foreach ($values as $name => $value) {
            if (array_intersect(preg_split('#[/\\\\]#', $value) ?: [], ['.', '..']) !== []) {
                $errors[$name] = ["[{$name}] cannot be [.] or [..], or hold one between slashes."];
            }
        }

        return $errors;
    }

    /**
     * The value of each path parameter that has one. One the application
     * fills is the actor's id on every method, not only where a body
     * creates: here it says whose address this is, and there is no request
     * without it.
     *
     * @return array<string, string>
     */
    protected function pathValues(ToolCall $call): array
    {
        $values = [];

        foreach ($call->definition->input->fields as $field) {
            if ($field->wire?->in !== WireIn::Path) {
                continue;
            }

            $value = match (true) {
                $field->filledFrom === 'auth' => $call->filledFromActor(),
                $field->hidden => null,
                default => $call->argument($field->path),
            };

            if ($value !== null) {
                $values[$field->path] = is_scalar($value) ? (string) $value : '';
            }
        }

        return $values;
    }

    /**
     * The fields that carry a staged file rather than a value, as path => id.
     *
     * They are kept out of the body: the executor turns each id into a real
     * UploadedFile and attaches it where the application's own file rules
     * will find it.
     *
     * @return array<string, string>
     */
    public function uploads(ToolCall $call): array
    {
        $uploads = [];

        foreach ($call->definition->input->fields as $field) {
            if ($field->format !== Uploads::FORMAT || $field->hidden) {
                continue;
            }

            $value = $call->argument($field->path);

            if (is_string($value) && $value !== '') {
                $uploads[$field->path] = $value;
            }
        }

        return $uploads;
    }

    /**
     * @return array<array-key, mixed>
     */
    protected function collect(ToolCall $call, WireIn $in): array
    {
        $values = [];

        foreach ($call->definition->input->fields as $field) {
            if ($field->wire?->in !== $in) {
                continue;
            }

            // A confirmation twin is hidden from the agent and filled here,
            // because the application does not fill it: the request expects
            // it from whoever is calling.
            if ($field->filledFrom === 'confirmation') {
                $base = $call->argument((string) Str::beforeLast($field->path, '_confirmation'));

                if ($base !== null) {
                    $values[$field->wire->name] = $base;
                }

                continue;
            }

            // Filled from the actor, not from the agent and not from
            // nowhere: a route's controller usually sets this itself, and a
            // value it then overwrites costs nothing, while a body that
            // omits it entirely is how a non-nullable column fails. Only
            // where the request creates: on an update the field is the
            // record's owner, and the policy that allowed the update was
            // never asked about reassigning it.
            if ($field->filledFrom === 'auth') {
                $value = $this->creates($call) ? $call->filledFromActor() : null;

                if ($value !== null) {
                    $values[$field->wire->name] = $value;
                }

                continue;
            }

            // Every other hidden field is the application's to fill, never
            // the agent's.
            if ($field->hidden) {
                continue;
            }

            // A wildcard path types the members of an array; the array itself
            // is a field of its own, and it carries the value.
            if (str_contains($field->path, '*')) {
                continue;
            }

            // A staged file travels as a file, not as the id the agent sent.
            if ($field->format === Uploads::FORMAT) {
                continue;
            }

            $value = $call->argument($field->path);

            if ($value === null) {
                continue;
            }

            Arr::set($values, $field->path, $this->value($field, $this->bounded($field, $value)));
        }

        return $values;
    }

    protected function creates(ToolCall $call): bool
    {
        $target = $call->definition->target;

        return ! $target instanceof RouteTarget || $target->method === 'POST';
    }

    /**
     * A page size past the schema's maximum is brought back to it, so a
     * list the tool caps at five rows is fetched as five and the next page
     * starts at six. Only that: any other number means something, and an
     * amount lowered from 150 to 100 is one nobody asked for, answered as
     * done. The code behind the tool holds those to its own rules.
     */
    protected function bounded(Field $field, mixed $value): mixed
    {
        if ($field->path !== 'per_page' || $field->max === null || ! is_numeric($value)) {
            return $value;
        }

        return min((int) $value, (int) $field->max);
    }

    /**
     * A list that travels as one delimited value, which is how Spatie reads
     * `sort=-created_at,title` and `fields[courses]=id,title`.
     */
    public function value(Field $field, mixed $value): mixed
    {
        $delimiter = $field->wire?->delimiter;

        if ($delimiter === null || ! is_array($value)) {
            return $value;
        }

        return implode($delimiter, array_map(
            fn (mixed $item): string => is_scalar($item) ? (string) $item : '',
            $value,
        ));
    }
}
