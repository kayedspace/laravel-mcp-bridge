<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Execution\ActionExecutor;
use KayedSpace\McpBridge\Manifest\CompileResult;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\Actions\ExportCourse;
use KayedSpace\McpBridge\Tests\Fixtures\Actions\PublishCourse;
use KayedSpace\McpBridge\Tests\Fixtures\Actions\RetitleCourse;
use KayedSpace\McpBridge\Tests\Fixtures\Actions\ReviewCourse;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\TestUser;
use KayedSpace\McpBridge\Tests\Fixtures\TokenUser;

function compileActions(): CompileResult
{
    config()->set('mcp-bridge.sources.action.enabled', true);
    config()->set('mcp-bridge.sources.action.paths', [__DIR__.'/../Fixtures/Actions']);

    return app(ManifestCompiler::class)->compile();
}

function runAction(string $tool, array $arguments = []): SourceResult
{
    return app(ActionExecutor::class)->execute(callTool(
        toolNamed($tool, compileActions()),
        $arguments,
        new TokenUser(['courses:write'], 9),
    ));
}

beforeEach(function (): void {
    PublishCourse::$authorized = true;
    app(Gate::class)->define('publish-courses', fn (): bool => true);
});

describe('discovery', function (): void {
    it('finds action classes and names them after themselves', function (): void {
        expect(compileActions()->names())->toContain('publish_course', 'archive_course');
    });

    it('reads the schema from rules() when the action has them', function (): void {
        $input = toolNamed('publish_course', compileActions())->input;

        expect($input->get('course_id')?->type->value)->toBe('integer')
            ->and($input->get('course_id')?->required)->toBeTrue()
            ->and($input->get('course_id')?->min)->toBe(1)
            ->and($input->get('announce')?->type->value)->toBe('boolean')
            ->and($input->get('note')?->nullable)->toBeTrue()
            ->and($input->get('note')?->max)->toBe(120);
    });

    it('reads the schema from the signature when it has no rules', function (): void {
        $input = toolNamed('archive_course', compileActions())->input;

        expect($input->get('courseId')?->type->value)->toBe('integer')
            ->and($input->get('courseId')?->required)->toBeTrue()
            ->and($input->get('reason')?->required)->toBeFalse();
    });

    it('takes its safety from the declaration, never from the class name', function (): void {
        $result = compileActions();

        expect(toolNamed('archive_course', $result)->safety->destructive)->toBeTrue()
            ->and(toolNamed('publish_course', $result)->safety->destructive)->toBeFalse();
    });
});

describe('execution', function (): void {
    it('validates with the action own rules before calling it', function (): void {
        $result = runAction('publish_course', ['course_id' => 0]);

        expect($result->status)->toBe(422)
            ->and($result->payload['errors'])->toHaveKey('course_id');
    });

    it('calls the action with the validated arguments, as the agent', function (): void {
        $result = runAction('publish_course', ['course_id' => 12, 'announce' => true, 'note' => 'now live']);

        expect($result->successful())->toBeTrue()
            ->and($result->payload)->toMatchArray([
                'id' => 12,
                'announced' => true,
                'note' => 'now live',
                'actor' => 9,
            ]);
    });

    it('drops what the rules never mentioned', function (): void {
        $result = runAction('publish_course', ['course_id' => 12, 'force' => true]);

        expect($result->successful())->toBeTrue()
            ->and($result->payload)->not->toHaveKey('force');
    });

    it('refuses when the action own authorize() says no', function (): void {
        PublishCourse::$authorized = false;

        $result = runAction('publish_course', ['course_id' => 12]);

        expect($result->status)->toBe(403)
            ->and($result->payload['message'])->toContain('not allowed');
    });

    it('calls an invokable action with its signature arguments', function (): void {
        $result = runAction('archive_course', ['courseId' => 3, 'reason' => 'outdated']);

        expect($result->payload)->toBe(['id' => 3, 'reason' => 'outdated']);
    });
});

describe('records, users and a named request', function (): void {
    beforeEach(function (): void {
        ReviewCourse::$throws = false;

        Schema::create('courses', function ($table): void {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->softDeletes();
            $table->timestamps();
        });
        Schema::create('users', function ($table): void {
            $table->id();
            $table->string('name');
            $table->string('email');
            $table->string('password');
            $table->timestamps();
        });

        Course::query()->insert(['id' => 4, 'title' => 'Cardiology']);
        AgentUser::query()->insert(['id' => 5, 'name' => 'Assignee', 'email' => 'a@example.com', 'password' => 'x']);
    });

    it('reads #[McpInput] on an action: the request fields, the record by id, and the caller hidden', function (): void {
        $input = toolNamed('rename_course', compileActions())->input;

        expect(array_keys($input->fields))->toContain('course', 'title', 'status', 'actor')
            ->and($input->get('course')?->description)->toBe('The id of the Course to use.')
            ->and($input->get('actor')?->hidden)->toBeTrue()
            ->and($input->get('actor')?->filledFrom)->toBe('auth')
            // The array parameter receives the input; it is not an input.
            ->and($input->get('data'))->toBeNull();
    });

    it('runs it with the record, the validated request array and the caller', function (): void {
        // Renaming to its own title passes the unique rule, which ignores the
        // record the call is about: the request was built with that record.
        $result = runAction('rename_course', ['course' => 4, 'title' => 'Cardiology', 'status' => 'published', 'actor' => 99]);

        expect($result->successful())->toBeTrue()
            ->and($result->payload)->toBe([
                'course' => 4,
                'data' => ['title' => 'Cardiology', 'status' => 'published'],
                'actor' => 9,
            ]);
    });

    it('validates with the request named, field by field', function (): void {
        $result = runAction('rename_course', ['course' => 4, 'status' => 'gone']);

        expect($result->status)->toBe(422)
            ->and($result->payload['errors'])->toHaveKeys(['title', 'status']);
    });

    it('refuses a missing required record instead of building a blank one', function (): void {
        $result = runAction('rename_course', ['title' => 'Renamed']);

        expect($result->status)->toBe(422)
            ->and($result->payload['errors'])->toHaveKey('course');
    });

    it('runs a rules-driven action with a record, a user the agent names and the caller', function (): void {
        $input = toolNamed('assign_course', compileActions())->input;

        expect(array_keys($input->fields))->toContain('course', 'assignee', 'note')
            ->and($input->get('assignee')?->hidden)->toBeFalse()
            ->and($input->get('by'))->toBeNull();

        $result = runAction('assign_course', ['course' => 4, 'assignee' => 5, 'note' => 'Welcome']);

        expect($result->successful())->toBeTrue()
            ->and($result->payload)->toBe(['course' => 4, 'data' => ['note' => 'Welcome'], 'assignee' => 5, 'by' => 9]);
    });

    it('refuses a user parameter that does not say whose it is, rules or not', function (): void {
        $result = compileActions();

        expect($result->names())->not->toContain('export_course')
            ->and($result->refusals['action:'.ExportCourse::class][0]->message)
            ->toContain('user: ['.TestUser::class.'] is a user')
            ->toContain("#[McpParam('user', fromAuth: true)]");
    });

    it('counts a name in security.fill_from_auth as the caller', function (): void {
        config()->set('mcp-bridge.security.fill_from_auth', ['user']);

        expect(toolNamed('export_course', compileActions())->input->get('user')?->filledFrom)->toBe('auth');
    });

    it('refuses the caller when it is not the type the action declares', function (): void {
        $result = runAction('approve_course', ['course' => 4]);

        expect($result->status)->toBe(403)
            ->and($result->payload['message'])->toContain('[AgentUser]');
    });

    it('refuses an action whose rules cannot be read, at build', function (): void {
        ReviewCourse::$throws = true;

        $result = compileActions();

        expect($result->names())->not->toContain('review_course')
            ->and($result->refusals['action:'.ReviewCourse::class][0]->message)->toContain('No tenant has been started.');
    });

    it('refuses the call when the rules cannot be read at call time, rather than running unvalidated', function (): void {
        $definition = toolNamed('review_course', compileActions());
        ReviewCourse::$throws = true;

        $result = app(ActionExecutor::class)->execute(callTool($definition, ['course_id' => 4], new TokenUser(['courses:write'], 9)));

        expect($result->status)->toBe(500)
            ->and($result->exception?->getMessage())->toContain('could not be read');
    });

    it('refuses #[McpInput] whose field is named like a parameter', function (): void {
        expect(compileActions()->refusals['action:'.RetitleCourse::class][0]->message)
            ->toContain('its field [title] is also a parameter of handle()');
    });
});
