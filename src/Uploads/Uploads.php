<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Uploads;

use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\ToolCall;

/**
 * How a file input is marked in a schema.
 *
 * A JSON Schema `format` rather than a flag on the field, because it is
 * exactly what format is for: the string is an upload id, and saying so in
 * the schema tells the agent and the executor the same thing in one place.
 */
final readonly class Uploads
{
    public const FORMAT = 'mcp-upload';

    /** What an input that takes one is said to be, beside what it is for. */
    public const DESCRIPTION = 'The upload_id of a file uploaded first, never the file itself.';

    /** Not theirs, ended, for another server and never made, all in the same words, so an id tells nobody whose it is. */
    public const UNKNOWN = 'There is no upload with this id for you to use here. It may have expired: upload the file again, and send the upload_id you are given, in a list where the input takes several files.';

    /** Whether anything in this schema takes a staged file. */
    public static function wanted(InputSchema $schema): bool
    {
        return self::fields($schema) !== [];
    }

    /**
     * The inputs that take a staged file, by path. Known by the file's rules
     * and not by the format, which a tool of another application can carry:
     * its ids are that application's.
     *
     * @return array<string, Field>
     */
    public static function fields(InputSchema $schema): array
    {
        return array_filter($schema->fields, fn (Field $field): bool => $field->file !== [] && ! $field->hidden);
    }

    /**
     * The upload ids a call sends, by the path of the value: `photos.0` for
     * the first of a list the schema names `photos.*`. What is no id at all
     * is an empty one, to be refused rather than left out without a word.
     *
     * @return array<string, string>
     */
    public static function in(ToolCall $call): array
    {
        $uploads = [];

        foreach (self::fields($call->definition->input) as $field) {
            foreach (self::values($call->arguments, explode('.', $field->path)) as $path => $value) {
                $uploads[$path] = is_scalar($value) ? (string) $value : '';
            }
        }

        return $uploads;
    }

    /**
     * What was sent at a field's path, `*` being each member of a list. An
     * empty text is nothing sent, as it is in a form.
     *
     * @param  list<string>  $segments
     * @return array<string, mixed>
     */
    protected static function values(mixed $sent, array $segments, string $at = ''): array
    {
        $segment = array_shift($segments);

        if ($segment === null) {
            return $sent === null || $sent === '' ? [] : [$at => $sent];
        }

        // One value where a list of them goes is no id, whatever it says.
        if ($segment === '*' && ! is_array($sent) && $sent !== null && $sent !== '') {
            return [$at => ''];
        }

        $values = [];

        foreach (is_array($sent) ? $sent : [] as $name => $value) {
            if ($segment === '*' || $segment === (string) $name) {
                $values += self::values($value, $segments, $at === '' ? (string) $name : "{$at}.{$name}");
            }
        }

        return $values;
    }
}
