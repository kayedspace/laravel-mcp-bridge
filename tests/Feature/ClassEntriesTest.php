<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Gate;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Lint\Finding;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\CompileResult;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\Actions\ArchiveCourse;
use KayedSpace\McpBridge\Tests\Fixtures\Actions\PublishCourse;
use KayedSpace\McpBridge\Tests\Fixtures\Commands\RecalculateStats;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\Jobs\RecalculateCourse;
use KayedSpace\McpBridge\Tests\Fixtures\Policies\CoursePolicy;

const CLASS_TOOLS = [
    'command' => ['command:stats:recalculate', RecalculateStats::class],
    'job' => ['job:'.RecalculateCourse::class, RecalculateCourse::class],
    'action' => ['action:'.PublishCourse::class, PublishCourse::class],
    'model' => ['model:'.Course::class.':list', Course::class],
];

beforeEach(function (): void {
    Gate::policy(Course::class, CoursePolicy::class);
    defineCommands();

    foreach (['job' => 'Jobs', 'action' => 'Actions', 'model' => ''] as $source => $directory) {
        config()->set("mcp-bridge.sources.{$source}.enabled", true);
        config()->set("mcp-bridge.sources.{$source}.paths", [__DIR__."/../Fixtures/{$directory}"]);
    }
});

/** @param array<class-string, mixed> $entries */
function compileWithEntries(array $entries): CompileResult
{
    config()->set('mcp-bridge.classes', $entries);

    return app(ManifestCompiler::class)->compile();
}

function classTool(string $id, CompileResult $result): ?ToolDefinition
{
    return collect($result->definitions)->firstWhere('candidateId', $id);
}

it('asks for a confirmation and limits a class\'s tool from its entry', function (string $id, string $class): void {
    $before = classTool($id, compileWithEntries([]));
    $after = classTool($id, compileWithEntries([$class => ['confirm' => 'Sure?', 'rate_limit' => '3/hour']]));

    expect($before->limits->rateLimit)->not->toBe('3/hour')
        ->and($after->authority->confirm)->toBeTrue()
        ->and($after->authority->confirmMessage)->toBe('Sure?')
        ->and($after->limits->rateLimit)->toBe('3/hour')
        ->and($after->origin['rate_limit'])->toBe('attribute or entry')
        ->and($after->authority->scopes)->toBe($before->authority->scopes);
})->with(CLASS_TOOLS);

it('takes a class\'s tools out', function (string $id, string $class): void {
    $result = compileWithEntries([$class => ['exclude' => true]]);

    expect(classTool($id, $result))->toBeNull()
        ->and($result->refusals[$id][0]->code)->toBe('MCP_BRIDGE_IGNORED');
})->with(CLASS_TOOLS);

it('opts nothing in, and takes nothing away that the code asks for', function (): void {
    $tools = fn (CompileResult $result): array => array_map(fn (ToolDefinition $tool): string => $tool->candidateId, $result->definitions);
    $before = compileWithEntries([]);
    $unmarked = collect($before->refusals)->filter(fn (array $refusals): bool => $refusals[0]->code === 'MCP_BRIDGE_NOT_EXPOSED')->keys()
        ->map(fn (string $id): string => explode(':', $id)[1])->filter(class_exists(...))->unique();
    $after = compileWithEntries([
        ...$unmarked->mapWithKeys(fn (string $class): array => [$class => ['tool' => true, 'exclude' => false, 'confirm' => true]])->all(),
        RecalculateStats::class => ['confirm' => false],
    ]);

    expect($unmarked)->not->toBeEmpty()
        ->and($tools($after))->toBe($tools($before))
        ->and(classTool('command:stats:recalculate', $after)->authority->confirm)->toBeTrue();
});

it('refuses a tool whose entry has a rate limit that is not one, rather than serving it with none', function (mixed $limit): void {
    $id = CLASS_TOOLS['job'][0];
    $refusal = compileWithEntries([RecalculateCourse::class => ['rate_limit' => $limit]])->refusals[$id][0] ?? null;

    expect($refusal?->code)->toBe('MCP_BRIDGE_INVALID_RATE_LIMIT')
        ->and($refusal?->message)->toContain('under classes');
})->with(['a word' => ['often'], 'a number' => [5], 'a list' => [['read' => '5/minute']]]);

it('has the lint name an entry that changes nothing', function (): void {
    config()->set('mcp-bridge.classes', [
        'App\\Jobs\\SendInvoces' => ['exclude' => true],
        PublishCourse::class => ['scopes' => ['courses:publish'], 'confirm' => true],
        ArchiveCourse::class => ['exclude' => true],
    ]);

    $findings = collect(app(Linter::class)->lint())->where('code', 'MCP_BRIDGE_LINT_UNKNOWN_CLASS')
        ->mapWithKeys(fn (Finding $finding): array => [$finding->subject => $finding->message]);

    expect($findings->keys()->all())->toBe(['classes.App\\Jobs\\SendInvoces', 'classes.'.PublishCourse::class])
        ->and($findings['classes.'.PublishCourse::class])->toContain('[scopes]');
});
