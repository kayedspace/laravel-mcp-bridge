<?php

declare(strict_types=1);

use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Schema\FormRequestReader;
use KayedSpace\McpBridge\Schema\JsonSchemaCompiler;
use KayedSpace\McpBridge\Schema\RuleMapper;
use KayedSpace\McpBridge\Tests\Fixtures\BookingRequest;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\CourseStatus;
use KayedSpace\McpBridge\Tests\Fixtures\CourseUpdateRequest;
use KayedSpace\McpBridge\Tests\Fixtures\Http\EnumPathController;
use KayedSpace\McpBridge\Tests\Fixtures\PostcodeMapper;
use KayedSpace\McpBridge\Tests\Fixtures\PostcodeRule;
use KayedSpace\McpBridge\Tests\Fixtures\RequestStateController;
use KayedSpace\McpBridge\Tests\Fixtures\RulesTenant;
use KayedSpace\McpBridge\Tests\Fixtures\StandInTenant;
use KayedSpace\McpBridge\Tests\Fixtures\TokenUser;

beforeEach(fn () => config(['mcp-bridge.mode' => 'opt-in']));

function defineRequestStateRoutes(): void
{
    Route::prefix('api/v1')->name('api.v1.')->middleware(SubstituteBindings::class)->group(function (): void {
        Route::put('edits/{course}', [RequestStateController::class, 'update'])->name('edits.update');
        Route::put('renames/{course}', [RequestStateController::class, 'rename'])->name('renames.update');
        Route::post('notes', [RequestStateController::class, 'note'])->name('notes.store');
        Route::post('bookings', [RequestStateController::class, 'book'])->name('bookings.store');
    });
}

function requestStateTool(string $routeName, string $method): ToolDefinition
{
    defineRequestStateRoutes();

    $definition = collect(app(ManifestCompiler::class)->compile()->definitions)
        ->firstWhere('candidateId', "route:api.v1.{$routeName}:{$method}");

    expect($definition)->toBeInstanceOf(ToolDefinition::class);

    return $definition;
}

/** The tool of a route with `{course_status}` in its path. */
function enumRouteTool(string $action = 'camel', ?string $where = null): ToolDefinition
{
    config(['mcp-bridge.mode' => 'opt-out']);

    $route = Route::middleware(SubstituteBindings::class)
        ->get('api/v1/shelves/{course_status}', [EnumPathController::class, $action])
        ->name('api.v1.shelves.show');

    if ($where !== null) {
        $route->where('course_status', $where);
    }

    return collect(app(ManifestCompiler::class)->compile()->definitions)
        ->firstOrFail(fn (ToolDefinition $tool): bool => str_starts_with($tool->candidateId, 'route:api.v1.shelves.show:'));
}

it('builds a typed field for every form request rule', function () {
    $input = toolNamed('create_course')->input;

    expect($input->get('title')->type)->toBe(FieldType::String)
        ->and($input->get('title')->required)->toBeTrue()
        ->and($input->get('title')->max)->toBe(255)
        ->and($input->get('price')->type)->toBe(FieldType::Number)
        ->and($input->get('price')->min)->toBe(0.0)
        ->and($input->get('status')->enum)->toBe(['draft', 'published'])
        ->and($input->get('summary')->nullable)->toBeTrue();
});

it('types route parameters from their constraints', function () {
    $input = toolNamed('get_course')->input;

    expect($input->get('course')->type)->toBe(FieldType::Integer)
        ->and($input->get('course')->required)->toBeTrue()
        ->and($input->get('course')->wire->in)->toBe(WireIn::Path);
});

it('lists the values of an enum the action takes from the path', function (string $action, array $values) {
    $type = app(JsonSchemaCompiler::class)->compile(enumRouteTool($action)->input, new JsonSchemaTypeFactory)['course_status']->toArray();

    expect($type['type'])->toBe('string')
        ->and($type['enum'] ?? [])->toBe($values);
})->with([
    'named as in the path' => ['snake', ['draft', 'published', 'archived']],
    'named in camel case, as Laravel binds it too' => ['camel', ['draft', 'published', 'archived']],
    'which can be null' => ['nullable', ['draft', 'published', 'archived']],
    'but not one of whole numbers, which Laravel does not bind' => ['wholeNumbers', []],
    'or the shorter list of #[McpParam]' => ['shortened', ['draft', 'published']],
]);

it('lists only the enum values the constraint of the route lets through', function (string $where, array $values) {
    expect(enumRouteTool(where: $where)->input->get('course_status')->enum)->toBe($values);
})->with([
    'a list of values' => ['draft|published|lost', ['draft', 'published']],
    'a pattern' => ['[a-z]+ed', ['published', 'archived']],
]);

it('lists no enum values when the application binds the parameter itself', function () {
    Route::bind('course_status', fn (string $value): CourseStatus => CourseStatus::from(strtolower($value)));

    expect(enumRouteTool()->input->get('course_status')->enum)->toBe([]);
});

it('leaves the refusal of a value outside the list to the route', function () {
    $tool = enumRouteTool();
    $runner = app(ToolRunner::class);

    expect($runner->run(callTool($tool, ['course_status' => 'draft']))->structured['data'])->toBe(['status' => 'draft'])
        ->and($runner->run(callTool($tool, ['course_status' => 'lost']))->errorCode)->toBe('MCP_BRIDGE_NOT_FOUND');
});

it('requires both ids on a nested route', function () {
    $input = toolNamed('get_course_lesson')->input;

    expect($input->get('course')->required)->toBeTrue()
        ->and($input->get('lesson')->required)->toBeTrue();
});

it('keeps dotted rules as nested paths with bracket wire names', function () {
    $input = toolNamed('list_courses')->input;

    expect($input->get('filter.title')->type)->toBe(FieldType::String)
        ->and($input->get('filter.title')->max)->toBe(100)
        ->and($input->get('filter.title')->wire->name)->toBe('filter[title]')
        ->and($input->get('filter.status')->enum)->toBe(['draft', 'published', 'archived']);
});

it('sends write inputs in the body and read inputs in the query', function () {
    expect(toolNamed('create_course')->input->get('title')->wire->in)->toBe(WireIn::Body)
        ->and(toolNamed('list_courses')->input->get('per_page')->wire->in)->toBe(WireIn::Query);
});

it('records a rule the schema subset cannot express instead of dropping it', function () {
    $field = toolNamed('create_course')->input->get('starts_at');

    expect($field->unexpressible)->toContain('it is required when status is published')
        ->and($field->format)->toBe('date');
});

it('hides fields the application fills from the authenticated user', function () {
    $field = toolNamed('create_course')->input->get('user_id');

    expect($field->hidden)->toBeTrue()
        ->and($field->filledFrom)->toBe('auth')
        ->and($field->required)->toBeFalse();
});

it('records where each field came from', function () {
    expect(toolNamed('get_course')->input->get('course')->origin)->toBe(['route-param'])
        ->and(toolNamed('create_course')->input->get('title')->origin)->toBe(['rules'])
        ->and(toolNamed('create_course')->input->get('user_id')->origin)->toBe(['rules', 'fill_from_auth']);
});

it('compiles the intermediate representation into illuminate json schema types', function () {
    $compiled = app(JsonSchemaCompiler::class)->compile(
        toolNamed('list_courses')->input,
        new JsonSchemaTypeFactory,
    );

    $filter = $compiled['filter']->toArray();

    expect(array_keys($compiled))->toContain('filter', 'per_page')
        ->and($filter['type'])->toBe('object')
        ->and($filter['properties']['title']['type'])->toBe('string')
        ->and($filter['properties']['title']['maxLength'])->toBe(100)
        ->and($filter['properties']['status']['enum'])->toBe(['draft', 'published', 'archived'])
        ->and($compiled['per_page']->toArray())->toMatchArray([
            'type' => 'integer',
            'minimum' => 1,
            'maximum' => 50,
        ]);
});

it('never compiles a hidden field into the agent facing schema', function () {
    $compiled = app(JsonSchemaCompiler::class)->compile(
        toolNamed('create_course')->input,
        new JsonSchemaTypeFactory,
    );

    expect($compiled)->not->toHaveKey('user_id')
        ->and($compiled)->toHaveKeys(['title', 'status', 'price']);
});

it('compiles a wildcard rule into an array of items', function () {
    $compiled = app(JsonSchemaCompiler::class)->compile(
        toolNamed('create_course')->input,
        new JsonSchemaTypeFactory,
    );

    expect($compiled['tags']->toArray())->toMatchArray([
        'type' => 'array',
        'items' => ['type' => 'string'],
    ]);
});

it('puts an unexpressible constraint into the description', function () {
    $compiled = app(JsonSchemaCompiler::class)->compile(
        toolNamed('create_course')->input,
        new JsonSchemaTypeFactory,
    );

    expect($compiled['starts_at']->toArray()['description'])->toContain('Also validated: it is required when status is published.')
        ->not->toContain('required_if');
});

it('hides the twin that a confirmed rule demands, and sends it anyway', function () {
    $input = toolNamed('create_course')->input;

    expect($input->get('access_code')?->hidden)->toBeFalse()
        ->and($input->get('access_code_confirmation'))->not->toBeNull()
        // Present so the executor knows its wire, invisible so the agent is
        // never asked to reproduce a form's own paperwork.
        ->and($input->get('access_code_confirmation')?->hidden)->toBeTrue()
        ->and($input->get('access_code_confirmation')?->filledFrom)->toBe('confirmation')
        // Filled for the agent, so nothing asks it to send the twin.
        ->and($input->get('access_code')?->unexpressible)->toBe([]);
});

describe('custom rule mappers', function () {
    it('lets an application say what its own rule means', function () {
        config(['mcp-bridge.schema.rule_mappers' => [PostcodeMapper::class]]);

        $field = app(RuleMapper::class)->map('postcode', ['required', new PostcodeRule], WireIn::Body);

        expect($field->pattern)->toBe('^[A-Z]{1,2}\d[A-Z\d]? ?\d[A-Z]{2}$')
            ->and($field->description)->toContain('UK postcode')
            // Without a mapper this is all the agent would have been told.
            ->and($field->unexpressible)->toBe([]);
    });

    it('falls back to saying a rule cannot be expressed when nothing maps it', function () {
        $field = app(RuleMapper::class)->map('postcode', ['required', new PostcodeRule], WireIn::Body);

        expect($field->pattern)->toBeNull()
            ->and($field->unexpressible)->toContain('further checks run when it is sent');
    });

    it('ignores a configured name that is not a mapper', function () {
        // A typo should not stop a manifest building.
        config(['mcp-bridge.schema.rule_mappers' => [PostcodeRule::class, 'App\\Gone']]);

        $field = app(RuleMapper::class)->map('title', 'required|string|max:10', WireIn::Body);

        expect($field->max)->toBe(10);
    });
});

describe('rules that need request state', function () {
    beforeEach(function () {
        RulesTenant::$current = null;
        StandInTenant::$calls = 0;
    });

    it('reads rules that need the bound model or the user, every field of them', function (string $routeName, string $method, array $fields) {
        expect(array_keys(requestStateTool($routeName, $method)->input->fields))->toContain(...$fields);
    })->with([
        'bound model' => ['edits.update', 'PUT', ['course', 'title', 'status']],
        'user' => ['notes.store', 'POST', ['note', 'team_id']],
    ]);

    it('lets the agent call a tool whose request reads the bound model', function () {
        Schema::create('courses', function ($table) {
            $table->id();
            $table->string('title');
            $table->string('status')->default('draft');
            $table->softDeletes();
            $table->timestamps();
        });
        Course::query()->insert(['id' => 1, 'title' => 'Cardiology']);

        $result = app(ToolRunner::class)->run(callTool(
            requestStateTool('edits.update', 'PUT'),
            ['course' => 1, 'title' => 'Renamed'],
            new TokenUser(['*']),
        ));

        expect($result->isError)->toBeFalse()
            ->and($result->structured['data'] ?? $result->structured)->toMatchArray(['id' => 1, 'title' => 'Renamed']);
    });

    it('binds only the models the signature type-hints, so an int parameter still reads as no rules', function () {
        expect(array_keys(requestStateTool('renames.update', 'PUT')->input->fields))->not->toContain('title');
    });

    it('leaves the registered route unbound and the guard alone', function () {
        requestStateTool('edits.update', 'PUT');

        $route = collect(Route::getRoutes()->getRoutes())->first(fn ($route) => $route->getName() === 'api.v1.edits.update');

        expect(fn () => $route->parameters())->toThrow(LogicException::class)
            ->and(auth()->hasUser())->toBeFalse();
    });

    it('reads a tenant-scoped request inside the context the application provides, and ends it', function () {
        config(['mcp-bridge.schema.context' => StandInTenant::class]);

        expect(array_keys(requestStateTool('bookings.store', 'POST')->input->fields))->toContain('practitioner_id', 'note')
            ->and(StandInTenant::$calls)->toBeGreaterThan(0)
            ->and(RulesTenant::$current)->toBeNull();
    });

    it('records what was thrown for a request it cannot read, for the lint', function () {
        $reader = app(FormRequestReader::class);

        $failures = $reader->failuresDuring(fn () => $reader->rulesFor(BookingRequest::class));

        expect($failures)->toHaveKey(BookingRequest::class)
            ->and($failures[BookingRequest::class])->toBeInstanceOf(Error::class)
            // Nothing is recorded outside a recording.
            ->and($reader->failuresDuring(fn () => null))->toBe([]);
    });

    it('refuses a configured context that is not one, instead of reading without it', function () {
        config(['mcp-bridge.schema.context' => PostcodeRule::class]);
        $reader = app(FormRequestReader::class);

        $failures = $reader->failuresDuring(fn () => $reader->rulesFor(CourseUpdateRequest::class));

        expect($failures[CourseUpdateRequest::class]->getMessage())->toContain('schema.context');
    });
});
