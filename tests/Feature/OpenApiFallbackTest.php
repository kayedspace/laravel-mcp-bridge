<?php

declare(strict_types=1);

use Dedoc\Scramble\Generator;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Doctor\Checkup;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Tests\Fixtures\OpenApiFallbackController;
use KayedSpace\McpBridge\Tests\Fixtures\RequestStateController;

beforeEach(function () {
    config(['mcp-bridge.mode' => 'opt-in']);

    Route::prefix('api/v1')->name('api.v1.')->middleware(SubstituteBindings::class)->group(function (): void {
        Route::post('courses/{course}/lessons', [OpenApiFallbackController::class, 'store'])->whereNumber('course')->name('lessons.store');
        Route::get('catalog/{section?}', [OpenApiFallbackController::class, 'browse'])->name('catalog.index');
        Route::post('courses/{course}/archive', [OpenApiFallbackController::class, 'archive'])->whereNumber('course')->name('courses.archive');
        Route::put('edits/{course}', [RequestStateController::class, 'update'])->name('edits.update');
        Route::post('bookings', [RequestStateController::class, 'book'])->name('bookings.store');
    });
});

function fallbackTool(string $routeName, string $method): ToolDefinition
{
    $definition = collect(app(ManifestCompiler::class)->compile()->definitions)
        ->firstWhere('candidateId', "route:api.v1.{$routeName}:{$method}");

    expect($definition)->toBeInstanceOf(ToolDefinition::class);

    return $definition;
}

function useRoutesDocument(): void
{
    config(['mcp-bridge.schema.openapi' => __DIR__.'/../Fixtures/openapi/routes.json']);
}

it('keeps today\'s schema when no document is configured', function () {
    $input = fallbackTool('lessons.store', 'POST')->input;

    expect($input->fields)->toHaveKey('course')->not->toHaveKeys(['title', 'notify']);
});

it('gives a route without rules the operation\'s body and query fields', function () {
    useRoutesDocument();

    $input = fallbackTool('lessons.store', 'POST')->input;

    expect($input->get('title')->required)->toBeTrue()
        ->and($input->get('title')->max)->toBe(120)
        ->and($input->get('title')->wire->in)->toBe(WireIn::Body)
        ->and($input->get('position')->type)->toBe(FieldType::Integer)
        ->and($input->get('tags.*')->type)->toBe(FieldType::String)
        ->and($input->get('meta.level')->enum)->toBe(['intro', 'advanced'])
        ->and($input->get('notify')->wire->in)->toBe(WireIn::Query)
        ->and($input->get('notify')->description)->toBe('Tell enrolled students.');
});

it('keeps the route\'s own parameter and leaves the document\'s name for it out', function () {
    useRoutesDocument();

    $input = fallbackTool('lessons.store', 'POST')->input;

    expect($input->get('courseId'))->toBeNull()
        ->and($input->get('course')->type)->toBe(FieldType::Integer)
        ->and($input->get('course')->wire->in)->toBe(WireIn::Path)
        ->and($input->get('course')->origin)->not->toContain('openapi:routes.json');
});

it('marks every field it adds with the document it came from', function () {
    useRoutesDocument();

    $input = fallbackTool('lessons.store', 'POST')->input;

    expect($input->get('title')->origin)->toBe(['openapi:routes.json'])
        ->and($input->get('notify')->origin)->toBe(['openapi:routes.json']);

    $this->artisan('mcp-bridge:tools', ['tool' => fallbackTool('lessons.store', 'POST')->name, '--explain' => true])
        ->expectsOutputToContain('openapi:routes.json')
        ->assertSuccessful();
});

it('adds nothing to a route whose rules were read', function () {
    useRoutesDocument();

    $input = fallbackTool('edits.update', 'PUT')->input;

    expect($input->get('documented_only'))->toBeNull()
        ->and($input->get('title')->origin)->not->toContain('openapi:routes.json');
});

it('stands in for rules that could not be read', function () {
    useRoutesDocument();

    $input = fallbackTool('bookings.store', 'POST')->input;

    expect($input->get('practitioner_id')->required)->toBeTrue()
        ->and($input->get('practitioner_id')->format)->toBe('uuid')
        ->and($input->get('slot')->format)->toBe('date-time')
        ->and($input->get('slot')->origin)->toBe(['openapi:routes.json']);
});

it('matches an optional route parameter to the document\'s placeholder', function () {
    useRoutesDocument();

    $input = fallbackTool('catalog.index', 'GET')->input;

    expect($input->get('q')->wire->in)->toBe(WireIn::Query)
        ->and($input->get('q')->description)->toBe('Search the titles.');
});

it('adds nothing for a route the document does not describe', function () {
    useRoutesDocument();

    expect(array_keys(fallbackTool('courses.archive', 'POST')->input->fields))->toEqualCanonicalizing(['course', 'idempotency_key']);
});

it('matches a document whose paths already carry the server prefix', function () {
    $document = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/openapi/routes.json'), true);
    $document['servers'] = [['url' => 'https://app.test']];
    $document['paths'] = ['/api/v1/bookings' => $document['paths']['/bookings']];

    $path = (string) tempnam(sys_get_temp_dir(), 'openapi');
    file_put_contents($path, json_encode($document));
    config(['mcp-bridge.schema.openapi' => $path]);

    try {
        expect(fallbackTool('bookings.store', 'POST')->input->get('slot'))->not->toBeNull();
    } finally {
        unlink($path);
    }
});

it('sends the fields it adds where the document says they go', function () {
    useRoutesDocument();

    $result = app(ToolRunner::class)->run(callTool(fallbackTool('lessons.store', 'POST'), [
        'course' => 4,
        'title' => 'Valves',
        'tags' => ['cardio'],
        'meta' => ['level' => 'intro'],
        'notify' => true,
    ]));

    expect($result->isError)->toBeFalse()
        ->and($result->structured['data']['course'])->toBe(4)
        ->and($result->structured['data']['body'])->toEqual(['title' => 'Valves', 'tags' => ['cardio'], 'meta' => ['level' => 'intro']])
        ->and($result->structured['data']['query'])->toHaveKey('notify');
});

describe('the doctor', function (): void {
    it('says nothing while no document is configured', function () {
        expect(app(Checkup::class)->schemaFallback())->toBeNull();
    });

    it('reports a document it cannot read', function () {
        config(['mcp-bridge.schema.openapi' => __DIR__.'/missing.json']);

        $check = app(Checkup::class)->schemaFallback();

        expect($check->ok)->toBeFalse()
            ->and($check->detail)->toContain('cannot be read');
    });

    it('reports scramble when it is not installed', function () {
        config(['mcp-bridge.schema.openapi' => 'scramble']);

        $check = app(Checkup::class)->schemaFallback();

        expect($check->ok)->toBe(class_exists(Generator::class));
    });
});

it('reads a route\'s inputs from the document Scramble generates', function () {
    config(['mcp-bridge.schema.openapi' => 'scramble', 'scramble.api_path' => 'api']);

    $input = fallbackTool('lessons.store', 'POST')->input;

    expect($input->get('title')->origin)->toBe(['openapi:scramble'])
        ->and($input->get('title')->type)->toBe(FieldType::String);
})->skip(! class_exists(Generator::class), 'dedoc/scramble is not installed');
