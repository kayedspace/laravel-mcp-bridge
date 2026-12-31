<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Console;

use Illuminate\Console\Command;
use KayedSpace\McpBridge\Console\Concerns\ReadsInput;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;

/**
 * The compiled surface as a file, for review, for diffing in a pull request,
 * and for anything that wants to read the tool set without running the app.
 *
 * OpenAPI is deliberately not generated here: when Scramble is installed it
 * already produces that document from the same declarations, and a second,
 * competing one would be worse than none.
 */
class ExportCommand extends Command
{
    use ReadsInput;

    protected $signature = 'mcp-bridge:export
        {--format=json : json or markdown}
        {--path= : Write to this file instead of standard output}
        {--diff= : Compare with an earlier JSON export, and exit 1 if anything differs}';

    protected $description = 'Export the compiled tools as JSON or Markdown';

    public function handle(ManifestCompiler $compiler): int
    {
        $definitions = $compiler->compile()->definitions;
        $diff = $this->stringOption('diff');

        if ($diff !== null) {
            return $this->diff($diff, $definitions);
        }

        $output = $this->stringOption('format', 'json') === 'markdown'
            ? $this->markdown($definitions)
            : (string) json_encode(
                array_map(fn (ToolDefinition $definition): array => $definition->toArray(), $definitions),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            );

        $path = $this->stringOption('path');

        if ($path === null) {
            $this->line($output);

            return self::SUCCESS;
        }

        file_put_contents($path, $output.PHP_EOL);

        $this->components->info(count($definitions)." tools written to [{$path}].");

        return self::SUCCESS;
    }

    /**
     * What changed since an earlier export, for a reviewer or a CI step: a
     * tool an agent could reach yesterday and cannot today, or one whose
     * schema or authority moved, is a change someone should see before it
     * ships. Exits as `diff` does: 0 when nothing differs, 1 when something
     * does, 2 when the earlier export cannot be read.
     *
     * @param  list<ToolDefinition>  $definitions
     */
    protected function diff(string $path, array $definitions): int
    {
        $before = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($before)) {
            $this->components->error("[{$path}] is not a JSON export of mcp-bridge:export.");

            return self::INVALID;
        }

        $old = [];

        foreach ($before as $tool) {
            if (is_array($tool) && is_string($tool['name'] ?? null)) {
                $old[$tool['name']] = $tool;
            }
        }

        $new = [];

        // Through JSON, so both sides compare as the file holds them.
        foreach ($definitions as $definition) {
            $new[$definition->name] = (array) json_decode((string) json_encode($definition->toArray()), true);
        }

        $lines = [];

        foreach (array_keys(array_diff_key($new, $old)) as $name) {
            $lines[] = "+ {$name}";
        }

        foreach (array_keys(array_diff_key($old, $new)) as $name) {
            $lines[] = "- {$name}";
        }

        foreach (array_intersect_key($new, $old) as $name => $tool) {
            $keys = self::changed($tool, $old[$name]);

            if ($keys !== []) {
                $lines[] = "~ {$name} (".implode(', ', $keys).')';
            }
        }

        if ($lines === []) {
            $this->components->info('No tool differs from ['.$path.'].');

            return self::SUCCESS;
        }

        foreach ($lines as $line) {
            $this->line($line);
        }

        return self::FAILURE;
    }

    /**
     * The keys two tools differ in, and within one that holds keys of its
     * own, which of those: a reworded confirmation is not a scope that moved.
     *
     * @param  array<array-key, mixed>  $one
     * @param  array<array-key, mixed>  $other
     * @return list<string>
     */
    protected static function changed(array $one, array $other, string $within = ''): array
    {
        $changed = [];

        foreach (array_keys($one + $other) as $key) {
            [$is, $was] = [$one[$key] ?? null, $other[$key] ?? null];
            $isKeyed = $within === '' && is_array($is) && is_array($was) && ! array_is_list($is) && ! array_is_list($was);

            if ($is !== $was) {
                $changed = [...$changed, ...($isKeyed ? self::changed($is, $was, "{$key}.") : [$within.$key])];
            }
        }

        return $changed;
    }

    /** @param list<ToolDefinition> $definitions */
    protected function markdown(array $definitions): string
    {
        $lines = ['# Tools', ''];

        foreach ($definitions as $definition) {
            $lines[] = "## `{$definition->name}`";
            $lines[] = '';
            $lines[] = $definition->description;
            $lines[] = '';
            $lines[] = "- Source: `{$definition->source}`";
            $lines[] = '- Target: `'.$definition->target->describe().'`';
            $lines[] = '- Safety: '.($definition->safety->destructive
                ? 'destructive'
                : ($definition->safety->readOnly ? 'read-only' : 'write'));

            if ($definition->authority->scopes !== []) {
                $lines[] = '- Scopes: `'.implode('`, `', $definition->authority->scopes).'`';
            }

            $lines[] = '';

            foreach ($definition->input->fields as $path => $field) {
                if ($field->hidden) {
                    continue;
                }

                $lines[] = "  - `{$path}` ({$field->type->value}".($field->required ? ', required' : '').')'
                    .($field->description === null ? '' : ": {$field->description}");
            }

            $lines[] = '';
        }

        return implode("\n", $lines);
    }
}
