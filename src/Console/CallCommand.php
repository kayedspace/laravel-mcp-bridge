<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Console;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Console\Concerns\ActsAsUser;
use KayedSpace\McpBridge\Console\Concerns\ReadsInput;
use KayedSpace\McpBridge\Data\ToolCall;
use KayedSpace\McpBridge\Data\ToolResult;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Support\Keys;

/**
 * Calls a tool from the shell, exactly as an agent would: the same
 * authorization, the same execution, the same shaping.
 *
 * The point is to answer "what does the agent actually get" without wiring up
 * a client, so it deliberately does not skip the gate. A destructive tool asks
 * for confirmation here too, and the handle it prints can be passed straight
 * back with --confirm.
 */
class CallCommand extends Command
{
    use ActsAsUser;
    use ReadsInput;

    protected $signature = 'mcp-bridge:call
        {tool : The tool to call}
        {--arg=* : An argument, as name=value; repeat for several}
        {--json= : All arguments at once, as a JSON object}
        {--as= : The user to call as, by id or email}
        {--scopes= : Comma separated scopes the call holds; defaults to every scope, which is *}
        {--confirm= : A confirmation handle from a previous call}';

    protected $description = 'Call a tool the way an agent would, and print what it returns';

    public function handle(ManifestRepository $manifest, ToolRunner $runner, AuthFactory $auth): int
    {
        $definition = $manifest->find($this->stringArgument('tool'));

        if ($definition === null) {
            $this->components->error(
                'No tool named ['.$this->stringArgument('tool').']. Run [mcp-bridge:tools --refused] to see what was found and why it is not exposed.',
            );

            return self::FAILURE;
        }

        $actor = $this->actor($auth);

        if ($actor === null) {
            $this->components->error($this->stringOption('as') === null
                ? 'Name the user to call as with --as, by id or email.'
                : 'No user matched ['.$this->stringOption('as').']. Pass --as with an id or an email.');

            return self::FAILURE;
        }

        $this->holdScopes($actor);

        $call = new ToolCall(
            definition: $definition,
            arguments: $this->toolArguments(),
            actor: $actor,
            requestId: (string) Str::uuid(),
            clientName: 'mcp-bridge:call',
            confirm: $this->stringOption('confirm'),
        );

        // The same pipeline a connected client goes through, gate and audit
        // included, because the question this answers is what the agent gets.
        return $this->report($runner->run($call));
    }

    /** @return array<string, mixed> */
    protected function toolArguments(): array
    {
        $json = $this->stringOption('json');

        if ($json !== null) {
            $decoded = json_decode($json, true);

            if (! is_array($decoded)) {
                $this->components->warn('The --json value is not an object, so it was ignored.');

                return [];
            }

            return Keys::strings($decoded);
        }

        $arguments = [];

        // A repeatable option arrives as an array whose entries are null when
        // the flag was passed without a value.
        foreach ((array) $this->option('arg') as $pair) {
            if (! is_string($pair) || ! str_contains($pair, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);

            // name=value is all a shell gives us, so a dotted name builds the
            // nesting the schema asked for: filter.status=published.
            Arr::set($arguments, $name, $this->cast($value));
        }

        return Keys::strings($arguments);
    }

    protected function cast(string $value): mixed
    {
        return match (true) {
            $value === 'true' => true,
            $value === 'false' => false,
            $value === 'null' => null,
            is_numeric($value) => $value + 0,
            str_contains($value, ',') => array_map('trim', explode(',', $value)),
            default => $value,
        };
    }

    protected function report(ToolResult $result): int
    {
        $this->newLine();

        if ($result->isError) {
            $this->components->error($result->errorCode ?? 'error');
        }

        $this->line($result->text);

        if ($result->structured !== null) {
            $this->newLine();
            $this->line((string) json_encode($result->structured, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return $result->isError ? self::FAILURE : self::SUCCESS;
    }
}
