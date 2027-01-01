<?php

declare(strict_types=1);

use Dedoc\Scramble\Attributes\Parameter as ScrambleParameter;
use Illuminate\Support\Facades\Route;
use KayedSpace\McpBridge\Data\ClassTarget;
use KayedSpace\McpBridge\Data\ToolCandidate;
use KayedSpace\McpBridge\Doctor\Checkup;
use KayedSpace\McpBridge\Lint\Finding;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Tests\Fixtures\BookingRequest;
use KayedSpace\McpBridge\Tests\Fixtures\RequestStateController;
use KayedSpace\McpBridge\Tests\Fixtures\RulesTenant;
use KayedSpace\McpBridge\Tests\Fixtures\StandInTenant;

/**
 * @param  list<Finding>  $findings
 * @return list<Finding>
 */
function findingsOf(array $findings, string $code): array
{
    return array_values(array_filter(
        $findings,
        fn (Finding $finding): bool => $finding->code === $code,
    ));
}

/** @return list<Finding> */
function lint(bool $all = false, ?string $only = null): array
{
    return app(Linter::class)->lint($all, $only);
}

it('says nothing about a healthy application', function (): void {
    defineApiRoutes();

    expect(findingsOf(lint(), 'MCP_BRIDGE_LINT_EMPTY'))->toBe([]);
});

it('warns when an application exposes nothing at all', function (): void {
    $findings = findingsOf(lint(), 'MCP_BRIDGE_LINT_EMPTY');

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->level)->toBe(Finding::WARNING)
        ->and($findings[0]->hint)->toContain('#[McpTool]');
});

it('reports a tool with no description, because an agent reads it', function (): void {
    defineApiRoutes();

    $subjects = array_map(
        fn (Finding $finding): string => $finding->subject,
        findingsOf(lint(), 'MCP_BRIDGE_LINT_NO_DESCRIPTION'),
    );

    expect($subjects)->toContain('route:api.v1.courses.show:GET');
});

it('fails on a rate limit that cannot be read, naming where it was written', function (): void {
    defineApiRoutes();
    config()->set('mcp-bridge.routes', ['api.v1.courses.index' => ['rate_limit' => '1000/day']]);

    $findings = findingsOf(lint(), 'MCP_BRIDGE_INVALID_RATE_LIMIT');

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->level)->toBe(Finding::ERROR)
        ->and($findings[0]->subject)->toBe('route:api.v1.courses.index:GET')
        ->and($findings[0]->message)->toContain('[routes.api.v1.courses.index.rate_limit]');
});

it('says nothing about a readable rate limit', function (): void {
    defineApiRoutes();
    config()->set('mcp-bridge.routes', ['api.v1.courses.index' => ['rate_limit' => '1000/hour']]);

    expect(findingsOf(lint(), 'MCP_BRIDGE_INVALID_RATE_LIMIT'))->toBe([]);
});

it('names tools the way the compiler does, so a prefixed model tool is no collision', function (): void {
    defineApiRoutes();
    config()->set('mcp-bridge.sources.model.enabled', true);
    config()->set('mcp-bridge.sources.model.paths', [__DIR__.'/../Fixtures']);
    config()->set('mcp-bridge.sources.model.operations', ['get']);

    expect(findingsOf(lint(), 'MCP_BRIDGE_LINT_COLLISION'))->toBe([]);

    config()->set('mcp-bridge.naming.source_prefixes', []);

    $subjects = array_map(fn (Finding $finding): string => $finding->subject, findingsOf(lint(), 'MCP_BRIDGE_LINT_COLLISION'));

    expect($subjects)->toContain('model:KayedSpace\\McpBridge\\Tests\\Fixtures\\Course:get');
});

it('notes a timeout on a source that cannot enforce it', function (): void {
    defineApiRoutes();

    $subjects = array_map(
        fn (Finding $finding): string => $finding->subject,
        findingsOf(lint(), 'MCP_BRIDGE_LINT_TIMEOUT_ADVISORY'),
    );

    expect($subjects)->toBe(['route:api.v1.reports.index:GET']);
});

it('warns about a model write that validates nothing beyond the database', function (): void {
    config()->set('mcp-bridge.sources.model.enabled', true);
    config()->set('mcp-bridge.sources.model.paths', [__DIR__.'/../Fixtures']);
    config()->set('mcp-bridge.sources.model.operations', ['list', 'create', 'update']);
    config()->set('mcp-bridge.sources.model.require_policy', false);

    $subjects = array_map(
        fn (Finding $finding): string => $finding->subject,
        findingsOf(lint(only: 'model'), 'MCP_BRIDGE_LINT_NO_RULES'),
    );

    expect($subjects)->toContain('model:KayedSpace\\McpBridge\\Tests\\Fixtures\\Course:create')
        ->and($subjects)->toContain('model:KayedSpace\\McpBridge\\Tests\\Fixtures\\Course:update')
        ->and($subjects)->not->toContain('model:KayedSpace\\McpBridge\\Tests\\Fixtures\\Course:list');
});

it('stays quiet about a choice unless asked', function (): void {
    defineApiRoutes();

    expect(findingsOf(lint(), 'MCP_BRIDGE_NOT_EXPOSED'))->toBe([])
        ->and(findingsOf(lint(all: true), 'MCP_BRIDGE_NOT_EXPOSED'))->not->toBe([]);
});

describe('commands', function (): void {
    it('errors on a command that opted in but was refused', function (): void {
        defineCommands();

        $findings = findingsOf(lint(only: 'command'), 'MCP_BRIDGE_SOURCE_REFUSED');

        expect($findings)->not->toBe([])
            ->and($findings[0]->level)->toBe(Finding::ERROR)
            ->and(array_map(fn (Finding $finding): string => $finding->subject, $findings))
            ->toContain('command:stats:unprotected');
    });

    it('errors on a command that would stop to ask a question', function (): void {
        defineCommands();

        $findings = findingsOf(lint(only: 'command'), 'MCP_BRIDGE_LINT_INTERACTIVE');

        expect($findings)->toHaveCount(1)
            ->and($findings[0]->subject)->toBe('command:stats:prompt')
            ->and($findings[0]->message)->toContain('ask() at')
            ->and($findings[0]->hint)->toContain('#[McpIgnore]');
    });

    it('leaves a command that never prompts alone', function (): void {
        defineCommands();

        $subjects = array_map(
            fn (Finding $finding): string => $finding->subject,
            findingsOf(lint(only: 'command'), 'MCP_BRIDGE_LINT_INTERACTIVE'),
        );

        expect($subjects)->not->toContain('command:stats:recalculate');
    });
});

describe('documentation divergence', function (): void {
    it('reports a field the docs and the MCP attribute describe differently', function (): void {
        defineDocumentedRoutes();

        $findings = findingsOf(lint(), 'MCP_BRIDGE_LINT_DIVERGENCE');

        expect($findings)->toHaveCount(1)
            ->and($findings[0]->subject)->toBe('route:api.v1.documented.store:POST')
            ->and($findings[0]->message)
            ->toContain('Where the course came from')
            ->toContain('Our wording for the source')
            ->and($findings[0]->hint)->toContain('The MCP attribute wins for the agent');
    });

    it('notes a documented parameter the agent never gets to see', function (): void {
        defineDocumentedRoutes();

        $findings = findingsOf(lint(all: true), 'MCP_BRIDGE_LINT_HIDDEN_DOC');

        expect($findings)->toHaveCount(1)
            ->and($findings[0]->level)->toBe(Finding::NOTE)
            ->and($findings[0]->message)->toContain('internal_flag');
    });
})->skip(
    fn (): bool => ! class_exists(ScrambleParameter::class),
    'dedoc/scramble is not installed.',
);

describe('servers.<key>.max_tools', function (): void {
    beforeEach(function (): void {
        defineApiRoutes();
        $this->count = count(app(ManifestRepository::class)->forServer('default'));
    });

    it('fails on a server that holds more tools than its limit, and drops none of them', function (): void {
        config(['mcp-bridge.servers.default.max_tools' => $this->count - 1]);

        $findings = findingsOf(lint(), 'MCP_BRIDGE_LINT_TOO_MANY_TOOLS');
        $check = collect(app(Checkup::class)->toolLimits())->sole();

        expect($findings)->toHaveCount(1)
            ->and($findings[0]->level)->toBe(Finding::ERROR)
            ->and($findings[0]->subject)->toBe('servers.default.max_tools')
            ->and($findings[0]->message)->toContain("[default] holds {$this->count} tools")->toContain('limit of '.($this->count - 1))
            ->and($check->ok)->toBeFalse()
            ->and($check->detail)->toContain("holds {$this->count} tools")
            ->and(app(ManifestRepository::class)->forServer('default'))->toHaveCount($this->count);
    });

    it('passes at the limit, and says how near it is', function (): void {
        config(['mcp-bridge.servers.default.max_tools' => (string) $this->count]);

        expect(findingsOf(lint(), 'MCP_BRIDGE_LINT_TOO_MANY_TOOLS'))->toBe([])
            ->and(collect(app(Checkup::class)->toolLimits())->sole())->ok->toBeTrue()->detail->toBe("{$this->count} of {$this->count}");
    });

    it('has no limit when unset, and counts each server for itself', function (): void {
        config(['mcp-bridge.servers.ops.max_tools' => 0]);

        expect(findingsOf(lint(), 'MCP_BRIDGE_LINT_TOO_MANY_TOOLS'))->toBe([])
            ->and(collect(app(Checkup::class)->toolLimits())->sole()->ok)->toBeTrue();
    });

    it('fails on a limit it cannot read, rather than have none', function (mixed $limit): void {
        config(['mcp-bridge.servers.default.max_tools' => $limit]);

        expect(findingsOf(lint(), 'MCP_BRIDGE_LINT_TOO_MANY_TOOLS')[0]->message)->toContain('not a whole number')
            ->and(collect(app(Checkup::class)->toolLimits())->sole()->ok)->toBeFalse();
    })->with(['many', -1, 2.5, true]);

    it('is not asked of a lint of one source, which counts only a part', function (): void {
        config(['mcp-bridge.servers.default.max_tools' => 0]);

        expect(findingsOf(lint(only: 'route'), 'MCP_BRIDGE_LINT_TOO_MANY_TOOLS'))->toBe([]);
    });
});

it('fails the command when something is broken, and passes when nothing is', function (): void {
    defineApiRoutes();

    $this->artisan('mcp-bridge:lint')->assertSuccessful();

    defineCommands();

    $this->artisan('mcp-bridge:lint --source=command')->assertFailed();
});

it('prints findings as json for CI', function (): void {
    defineCommands();

    $this->artisan('mcp-bridge:lint --source=command --json')
        ->expectsOutputToContain('MCP_BRIDGE_LINT_INTERACTIVE')
        ->assertFailed();
});

it('does not fail the lint over a framework command nobody opted in', function (): void {
    config()->set('mcp-bridge.sources.command.enabled', true);

    $errors = array_filter(lint(), fn ($finding): bool => $finding->level === 'error');
    $messages = array_map(fn ($finding): string => $finding->message, $errors);

    // migrate is on the built-in deny list and carries no #[McpTool]. Nobody
    // asked for it, so it is not a mistake anyone has to fix.
    expect(implode(' ', $messages))->not->toContain('migrate');
});

it('warns about an attribute nothing on that source reads', function (): void {
    config()->set('mcp-bridge.sources.action.enabled', true);
    config()->set('mcp-bridge.sources.action.paths', [__DIR__.'/../Fixtures/Actions']);

    $messages = array_map(
        fn (Finding $finding): string => $finding->message,
        array_values(array_filter(
            findingsOf(lint(), 'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE'),
            fn (Finding $finding): bool => str_contains($finding->subject, 'QueuedLookalike'),
        )),
    );

    expect($messages)->toHaveCount(2)
        ->and(implode(' ', $messages))->toContain('#[McpQueue] is read on job tools')
        ->and(implode(' ', $messages))->toContain("#[McpParam('nothing_here')] names a field this tool does not have");
});

it('reads #[McpInput] on an action, so says nothing about it', function (): void {
    config()->set('mcp-bridge.sources.action.enabled', true);
    config()->set('mcp-bridge.sources.action.paths', [__DIR__.'/../Fixtures/Actions']);

    $subjects = array_map(
        fn (Finding $finding): string => $finding->subject,
        findingsOf(lint(), 'MCP_BRIDGE_LINT_UNREAD_ATTRIBUTE'),
    );

    expect($subjects)->not->toContain('action:KayedSpace\McpBridge\Tests\Fixtures\Actions\RenameCourse');
});

describe('rules that cannot be read', function (): void {
    beforeEach(function (): void {
        RulesTenant::$current = null;
        Route::post('api/v1/bookings', [RequestStateController::class, 'book'])->name('api.v1.bookings.store');
    });

    it('fails on a request whose rules throw, naming the exception', function (): void {
        $findings = findingsOf(lint(), 'MCP_BRIDGE_LINT_RULES_UNREADABLE');

        expect($findings)->toHaveCount(1)
            ->and($findings[0]->level)->toBe(Finding::ERROR)
            ->and($findings[0]->subject)->toBe('route:api.v1.bookings.store:POST')
            ->and($findings[0]->message)->toContain(BookingRequest::class)
            ->and($findings[0]->message)->toContain('Error: Call to a member function exists() on null')
            ->and($findings[0]->hint)->toContain('schema.context');
    });

    it('only warns once schema.openapi describes the inputs the rules could not', function (): void {
        config()->set('mcp-bridge.schema.openapi', __DIR__.'/../Fixtures/openapi/routes.json');

        $findings = findingsOf(lint(), 'MCP_BRIDGE_LINT_RULES_UNREADABLE');

        expect($findings)->toHaveCount(1)
            ->and($findings[0]->level)->toBe(Finding::WARNING)
            ->and($findings[0]->message)->toContain('come from schema.openapi instead');
    });

    it('says nothing once the context gives the rules what they need', function (): void {
        config()->set('mcp-bridge.schema.context', StandInTenant::class);

        expect(findingsOf(lint(), 'MCP_BRIDGE_LINT_RULES_UNREADABLE'))->toBe([]);
    });
});

it('says each reason a field was left out once, with every field it covers, in the number of the fields', function (): void {
    $candidate = new ToolCandidate(source: 'filament', id: 'filament:Tickets:list', target: new ClassTarget('Tickets'), meta: ['omitted' => [
        'replies_count' => 'its value is an aggregate the panel adds to its own query',
        'notes_count' => 'its value is an aggregate the panel adds to its own query',
        'photo' => 'it shows an image, which never reaches an agent',
        'sort.secret' => 'a sort on a withheld, redacted or hidden field',
        'sort.code' => 'a sort on a withheld, redacted or hidden field',
    ]]);

    $said = (fn (): array => $this->omittedFields($candidate))->call(app(Linter::class))[0]->message;

    expect($said)->toBe(
        'Left out of what the agent is given, because their value is an aggregate the panel adds to its own query: replies_count, notes_count.'
        .' Left out because it shows an image, which never reaches an agent: photo.'
        .' Left out as a sort on a withheld, redacted or hidden field: sort.secret, sort.code.',
    );
});

it('advises on what was left out: a field, an input of a list, or both', function (array $omitted, array $says, array $never): void {
    $candidate = new ToolCandidate(source: 'filament', id: 'filament:Tickets:list', target: new ClassTarget('Tickets'), meta: ['omitted' => $omitted]);

    $hint = (string) (fn (): array => $this->omittedFields($candidate))->call(app(Linter::class))[0]->hint;

    expect($hint)->toContain(...$says);

    foreach ($never as $words) {
        expect($hint)->not->toContain($words);
    }
})->with([
    'a field' => [['summary' => 'its value is computed by a closure'], ['Give it a plain attribute'], ['form field']],
    'a filter' => [['filter.mine' => 'its form has no field an agent can fill'], ['form field'], ['Give it a plain attribute']],
    'the search' => [['search' => 'the table searches a withheld, redacted or hidden field'], ['form field'], ['Give it a plain attribute']],
    'both' => [['summary' => 'its value is computed by a closure', 'sort.secret' => 'a sort on a withheld, redacted or hidden field'], ['Give it a plain attribute', 'form field'], []],
]);
