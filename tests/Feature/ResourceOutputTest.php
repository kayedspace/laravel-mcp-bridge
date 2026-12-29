<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Contracts\ExecutesTools;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Data\InputSchema;
use KayedSpace\McpBridge\Data\Output;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Output\OutputShaper;
use KayedSpace\McpBridge\Server\GeneratedTool;
use KayedSpace\McpBridge\Tests\Fixtures\Course;
use KayedSpace\McpBridge\Tests\Fixtures\CourseJsonApiResource;
use KayedSpace\McpBridge\Tests\Fixtures\Lesson;

/**
 * What a controller returns is the framework's business, not this package's:
 * the executor reads the rendered response, so an API Resource, a collection,
 * a paginator and a helper's nested array all arrive as JSON without the
 * package knowing which it was.
 *
 * Worth testing anyway, because the shaper's unwrapping is written for the
 * exact shapes resources produce and every other fixture imitates them by
 * hand. A test against an imitation proves the imitation.
 */
function shapeResource(string $tool, array $arguments = []): array
{
    config(['mcp-bridge.mode' => 'opt-in']);

    defineResourceRoutes();

    $definitions = app(ManifestCompiler::class)->compile()->definitions;

    foreach ($definitions as $definition) {
        if ($definition->name === $tool) {
            $result = app(ExecutesTools::class)->execute(callTool($definition, $arguments));

            return [$result, app(OutputShaper::class)->shape($result, $definition)];
        }
    }

    throw new RuntimeException("No tool named [{$tool}].");
}

beforeEach(function (): void {
    Schema::create('courses', function ($table): void {
        $table->id();
        $table->string('title');
        $table->string('status')->default('draft');
        $table->softDeletes();
        $table->timestamps();
    });

    Course::query()->insert([
        ['id' => 1, 'title' => 'Cardiology', 'status' => 'published'],
        ['id' => 2, 'title' => 'Neurology', 'status' => 'published'],
        ['id' => 3, 'title' => 'Oncology', 'status' => 'draft'],
    ]);
});

it('unwraps a single resource', function (): void {
    [$result, $shaped] = shapeResource('get_catalogue', ['course' => 1]);

    expect($result->status)->toBe(200)
        // The resource wrapped it in `data`; the agent gets the record.
        ->and($shaped->structured['data'])->toBe(['id' => 1, 'title' => 'Cardiology', 'status' => 'published']);
});

it('unwraps a resource collection into a list', function (): void {
    [, $shaped] = shapeResource('list_catalogues');

    expect($shaped->structured['data'])->toHaveCount(3)
        ->and($shaped->structured['data'][0]['title'])->toBe('Cardiology')
        ->and($shaped->text)->toContain('Returned 3 of 3 items');
});

it('carries the data in the text as well, for a client that reads only text', function (): void {
    [, $shaped] = shapeResource('list_catalogues');

    // The summary line, then the structured content as JSON: the protocol
    // asks for both, and a client that never reads structuredContent was
    // being handed the summary alone.
    [$summary, $json] = explode("\n", $shaped->text, 2);

    expect($summary)->toBe('Returned 3 of 3 items.')
        ->and(json_decode($json, true))->toBe($shaped->structured);
});

it('keeps the data in the text when structured content is switched off', function (): void {
    config(['mcp-bridge.output.structured' => false]);

    [, $shaped] = shapeResource('get_catalogue', ['course' => 1]);

    expect($shaped->structured)->toBeNull()
        ->and($shaped->text)->toContain('"title":"Cardiology"');
});

it('keeps the paging of a paginated resource collection and drops its noise', function (): void {
    [, $shaped] = shapeResource('paged_catalogue');

    expect($shaped->structured['data'])->toHaveCount(2)
        ->and($shaped->structured['pagination'])->toMatchArray([
            'current_page' => 1,
            'per_page' => 2,
            'total' => 3,
            'last_page' => 2,
        ])
        // links is a page of URLs an agent cannot use and should not read.
        ->and($shaped->structured)->not->toHaveKey('links');
});

it('renders resources nested inside a helper return value', function (): void {
    [, $shaped] = shapeResource('summary_catalogue');

    $data = $shaped->structured['data'];

    expect($data['newest'])->toBe(['id' => 1, 'title' => 'Cardiology', 'status' => 'published'])
        ->and($data['all'])->toHaveCount(3)
        ->and($data['count'])->toBe(3);
});

it('reports nested list cuts in the text and metadata', function (bool $structured): void {
    config(['mcp-bridge.output.max_items' => 2, 'mcp-bridge.output.structured' => $structured]);

    [, $shaped] = shapeResource('summary_catalogue');
    [$summary, $json] = explode("\n", $shaped->text, 2);
    $data = json_decode($json, true);

    expect($summary)->toEndWith('Nested lists were limited to 2 items.')
        ->and($data['data']['all'])->toHaveCount(2)
        ->and($data['data']['count'])->toBe(3)
        ->and($shaped->structured)->toBe($structured ? $data : null)
        ->and($shaped->meta)->toBe(['truncated' => true]);
})->with([true, false]);

it('keeps metadata a resource attached on purpose', function (): void {
    [, $shaped] = shapeResource('annotated_catalogue');

    expect($shaped->structured['data']['title'])->toBe('Cardiology')
        ->and($shaped->structured['meta'])->toBe(['generated_by' => 'the catalogue team']);
});

describe('a JSON:API document', function (): void {
    /** Laravel's own JsonApiResource output, since an imitation proves the imitation. */
    function jsonApiDocument(mixed $resource): array
    {
        $request = Request::create('/api/courses');
        app()->instance('request', $request);

        return $resource->response($request)->getData(true);
    }

    function jsonApiCourse(int $id): Course
    {
        return (new Course)->forceFill(['id' => $id, 'title' => "Course {$id}", 'status' => 'published'])
            ->setRelation('lessons', new Collection([
                (new Lesson)->forceFill(['id' => $id * 10, 'title' => "Lesson {$id}", 'password' => 'secret']),
            ]));
    }

    it('is shaped as rows, with the related records those rows point at', function (): void {
        config(['mcp-bridge.output.max_items' => 2]);

        $document = jsonApiDocument(CourseJsonApiResource::collection(
            new Collection(array_map(jsonApiCourse(...), [1, 2, 3])),
        ));

        // No meta: this used to stay wrapped and come back as one record.
        expect(array_keys($document))->toBe(['data', 'included']);

        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), definition(name: 'list_courses'));

        expect($shaped->text)->toStartWith('Returned 2 of 3 items.')
            ->and($shaped->structured['data'])->toHaveCount(2)
            // Only the lessons of the two rows shown, redacted like the rows.
            ->and(array_column($shaped->structured['included'], 'id'))->toBe(['10', '20'])
            ->and(json_encode($shaped->structured))->not->toContain('secret');
    });

    it('counts the related records against the token budget with their rows', function (): void {
        // The rows alone fit easily; their lessons do not.
        config(['mcp-bridge.output.token_budget' => 200]);

        $courses = array_map(function (int $id): Course {
            $course = jsonApiCourse($id);
            $course->lessons->first()?->forceFill(['title' => str_repeat('x', 400)]);

            return $course;
        }, [1, 2, 3]);

        $document = jsonApiDocument(CourseJsonApiResource::collection(new Collection($courses)));
        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), definition(name: 'list_courses'));

        expect($shaped->structured['data'])->toHaveCount(1)
            ->and($shaped->structured['included'])->toHaveCount(1)
            ->and($shaped->meta)->toBe(['truncated' => true]);
    });

    it('leaves a single resource with nothing related in its JSON:API shape while output.jsonapi is off', function (): void {
        $course = (new Course)->forceFill(['id' => 1, 'title' => 'Course 1', 'status' => 'published']);

        $resource = new class($course) extends CourseJsonApiResource
        {
            /** @return array<string, string> */
            public function toLinks(Request $request): array
            {
                return ['self' => '/api/courses/1'];
            }
        };

        $shaped = app(OutputShaper::class)->shape(
            new SourceResult(200, jsonApiDocument($resource)),
            definition(name: 'get_course'),
        );

        expect(array_keys($shaped->structured['data']))->toBe(['id', 'type', 'attributes', 'links'])
            ->and($shaped->structured['data']['links'])->toBe(['self' => '/api/courses/1']);
    });

    it('keeps the related records of a single resource', function (): void {
        $document = jsonApiDocument(new CourseJsonApiResource(jsonApiCourse(1)));

        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), definition(name: 'get_course'));

        expect($shaped->structured['data']['attributes']['title'])->toBe('Course 1')
            ->and($shaped->structured['included'][0]['attributes']['title'])->toBe('Lesson 1');
    });

    it('flattens each resource and inlines what was included, with output.jsonapi on', function (): void {
        config(['mcp-bridge.output.jsonapi' => true]);

        $document = jsonApiDocument(CourseJsonApiResource::collection(
            new Collection(array_map(jsonApiCourse(...), [1, 2])),
        ));

        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), definition(name: 'list_courses'));

        expect($shaped->structured['data'][0])->toBe([
            'id' => '1',
            'title' => 'Course 1',
            'status' => 'published',
            // Inlined and redacted like the row that carries it.
            'lessons' => [['id' => '10', 'title' => 'Lesson 1']],
        ])->and($shaped->structured)->not->toHaveKey('included');
    });

    it('leaves a related record it was not sent as its id', function (): void {
        config(['mcp-bridge.output.jsonapi' => true]);

        $document = jsonApiDocument(new CourseJsonApiResource(jsonApiCourse(1)));
        unset($document['included']);

        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), definition(name: 'get_course'));

        expect($shaped->structured['data']['lessons'])->toBe(['10']);
    });

    it('applies the declared output fields to the attributes', function (): void {
        config(['mcp-bridge.output.jsonapi' => true]);

        $document = jsonApiDocument(new CourseJsonApiResource(jsonApiCourse(1)));
        $definition = definition(name: 'get_course');
        $definition = new ToolDefinition(...[...get_object_vars($definition), 'output' => new Output(fields: ['id', 'title'])]);

        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), $definition);

        expect($shaped->structured['data'])->toBe(['id' => '1', 'title' => 'Course 1']);
    });

    it('advertises no inferred JSON:API record shape once it sends records flattened', function (): void {
        $inferred = new InputSchema([
            'type' => new Field('type', FieldType::String),
            'attributes.title' => new Field('attributes.title', FieldType::String),
        ]);
        $definition = definition(name: 'get_course');
        $definition = new ToolDefinition(...[...get_object_vars($definition), 'output' => new Output(schema: $inferred)]);
        $advertised = fn (): array => app(GeneratedTool::class, ['definition' => $definition])->outputSchema(new JsonSchemaTypeFactory);

        expect($advertised()['data']->toArray()['properties'])->toHaveKeys(['type', 'attributes']);

        config(['mcp-bridge.output.jsonapi' => true]);

        // Nothing certain is left to promise, so nothing is.
        expect($advertised())->toBe([]);
    });

    it('keeps the paging and the related records of a paginated list', function (): void {
        $document = jsonApiDocument(CourseJsonApiResource::collection(new LengthAwarePaginator(
            new Collection(array_map(jsonApiCourse(...), [1, 2])), 40, 2, 1, ['path' => 'http://localhost/api/courses'],
        )));

        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), definition(name: 'list_courses'));

        expect($shaped->structured['pagination']['total'] ?? null)->toBe(40)
            ->and($shaped->structured['included'])->toHaveCount(2);
    });
});
