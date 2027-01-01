<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
use KayedSpace\McpBridge\Data\SourceResult;
use KayedSpace\McpBridge\Data\ToolDefinition;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Output\OutputShaper;
use KayedSpace\McpBridge\Tests\Fixtures\InvoiceController;

beforeEach(function (): void {
    config(['mcp-bridge.mode' => 'opt-in']);

    Route::prefix('api/v1')->name('api.v1.')->group(function (): void {
        Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
        Route::post('invoices', [InvoiceController::class, 'store'])->name('invoices.store');
    });
});

function invoiceTool(string $name): ToolDefinition
{
    return toolNamed($name, app(ManifestCompiler::class)->compile());
}

describe('output', function (): void {
    it('removes what the attribute, the source and the entry withhold, read when called', function (): void {
        $tool = invoiceTool('list_invoices');

        config([
            'mcp-bridge.sources.route.withhold' => ['cost'],
            'mcp-bridge.routes' => ['api.v1.invoices.index' => ['withhold' => ['customer']]],
        ]);

        $result = app(ToolRunner::class)->run(callTool($tool));

        expect($result->structured['data'])->toBe([['id' => 1]])
            ->and($result->structured)->not->toHaveKey('meta');
    });

    it('removes a dotted name where the answer nests it, and nowhere else', function (string $name, array $left): void {
        config(['mcp-bridge.routes' => ['api.courses.index' => ['withhold' => [$name]]]]);
        $order = [
            'id' => 1,
            'address' => 'Depot 4',
            'customer' => ['name' => 'Huda', 'address' => 'Nile St 1'],
            'stops' => ['north' => ['address' => 'Gate 7']],
            'lines' => [['sku' => 'A', 'supplier' => ['address' => 'Dock 9', 'customer' => ['address' => 'Quay 2']]]],
        ];

        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, ['data' => [$order]]), definition());

        expect(array_values(array_filter(['Depot 4', 'Nile St 1', 'Gate 7', 'Dock 9', 'Quay 2'], fn (string $address): bool => str_contains($shaped->text, $address))))->toBe($left)
            ->and($shaped->structured['data'][0]['customer']['name'])->toBe('Huda');
    })->with([
        'inside a key, at any depth' => ['customer.address', ['Depot 4', 'Gate 7', 'Dock 9']],
        'inside a list\'s items' => ['lines.supplier.address', ['Depot 4', 'Nile St 1', 'Gate 7', 'Quay 2']],
        'inside a list\'s items, starred' => ['lines.*.supplier.address', ['Depot 4', 'Nile St 1', 'Gate 7', 'Quay 2']],
        'under any key of a map' => ['stops.*.address', ['Depot 4', 'Nile St 1', 'Dock 9', 'Quay 2']],
        'of the record alone' => ['data.address', ['Nile St 1', 'Gate 7', 'Dock 9', 'Quay 2']],
        'by its last part, everywhere' => ['address', []],
        'a name that is only part of a key' => ['omer.address', ['Depot 4', 'Nile St 1', 'Gate 7', 'Dock 9', 'Quay 2']],
    ]);

    it('drops the related records of a withheld relationship', function (): void {
        config(['mcp-bridge.routes' => ['api.courses.index' => ['withhold' => ['author']]]]);

        $document = [
            'data' => [[
                'type' => 'courses',
                'id' => '1',
                'attributes' => ['title' => 'Course 1'],
                'relationships' => [
                    'lessons' => ['data' => [['type' => 'lessons', 'id' => '10']]],
                    'author' => ['data' => ['type' => 'users', 'id' => '5']],
                ],
            ]],
            'included' => [
                ['type' => 'lessons', 'id' => '10', 'attributes' => ['title' => 'Lesson 1']],
                ['type' => 'users', 'id' => '5', 'attributes' => ['name' => 'Someone']],
            ],
        ];

        $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), definition());

        expect(array_column($shaped->structured['included'], 'type'))->toBe(['lessons'])
            ->and(json_encode($shaped->structured))->not->toContain('Someone');
    });
});

it('withholds and redacts paging as it does the rows', function (): void {
    config(['mcp-bridge.security.withhold' => ['total'], 'mcp-bridge.security.redact' => ['cursor']]);
    $page = ['data' => [['id' => 1]], 'meta' => ['total' => 340, 'per_page' => 1, 'next_cursor' => 'abc']];

    $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $page), definition());

    expect($shaped->structured['pagination'])->toBe(['per_page' => 1])
        ->and($shaped->text)->not->toContain('340')->not->toContain('abc');
});

it('withholds the paging and the meta under a withheld meta', function (): void {
    config(['mcp-bridge.security.withhold' => ['meta']]);
    $page = ['data' => [['id' => 1]], 'meta' => ['total' => 340, 'next_cursor' => 'abc', 'region' => 'eu']];

    $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $page), definition());

    expect($shaped->structured)->toBe(['data' => [['id' => 1]]])
        ->and($shaped->text)->not->toContain('340')->not->toContain('abc')->not->toContain('eu');
});

it('withholds the related records under a withheld included', function (bool $flatten): void {
    config(['mcp-bridge.security.withhold' => ['included'], 'mcp-bridge.output.jsonapi' => $flatten]);
    $document = [
        'data' => [['type' => 'courses', 'id' => '1', 'attributes' => ['title' => 'Algebra'], 'relationships' => ['teacher' => ['data' => ['type' => 'people', 'id' => '9']]]]],
        'included' => [['type' => 'people', 'id' => '9', 'attributes' => ['name' => 'Ms Hidden']]],
    ];

    $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $document), definition());

    expect($shaped->structured)->not->toHaveKey('included')
        ->and($shaped->text)->not->toContain('Ms Hidden');
})->with(['as sent' => [false], 'flattened' => [true]]);

it('keeps the paging and the meta when only links are withheld', function (): void {
    config(['mcp-bridge.security.withhold' => ['links']]);
    $page = ['data' => [['id' => 1]], 'links' => ['next' => 'https://example.test/?page=2'], 'meta' => ['total' => 340, 'region' => 'eu']];

    $shaped = app(OutputShaper::class)->shape(new SourceResult(200, $page), definition());

    expect($shaped->structured['pagination'])->toBe(['total' => 340])
        ->and($shaped->structured['meta'])->toBe(['region' => 'eu'])
        ->and($shaped->text)->not->toContain('example.test');
});

describe('input', function (): void {
    it('hides what the attribute, the source and the entry withhold, and a list whose items hold one whole', function (): void {
        config([
            'mcp-bridge.sources.route.withhold_input' => ['discount'],
            'mcp-bridge.routes' => ['api.v1.invoices.store' => ['withhold_input' => ['lines.*.price']]],
        ]);

        $input = invoiceTool('create_invoice')->input;

        expect($input->get('customer')->hidden)->toBeFalse()
            ->and($input->get('discount')->hidden)->toBeTrue()
            ->and($input->get('note')->hidden)->toBeTrue()
            ->and($input->get('lines')->hidden)->toBeTrue()
            ->and($input->get('lines.*.item')->hidden)->toBeTrue()
            ->and($input->get('discount')->origin)->toContain('route:withhold_input');
    });

    it('refuses a withheld field sent anyway, by name, including one added after the manifest was built', function (): void {
        config(['mcp-bridge.routes' => ['api.v1.invoices.store' => ['withhold_input' => ['lines.*.price']]]]);
        $tool = invoiceTool('create_invoice');

        config(['mcp-bridge.sources.route.withhold_input' => ['discount']]);

        $result = app(ToolRunner::class)->run(callTool($tool, [
            'customer' => 'Acme',
            'discount' => 5,
            'note' => 'x',
            'lines' => [['item' => 'Chair', 'price' => 1]],
        ]));

        expect($result->isError)->toBeTrue()
            ->and($result->structured['errors'])->toHaveKeys(['discount', 'note', 'lines']);
    });

    it('reads a field of a list\'s items with or without its star', function (): void {
        config(['mcp-bridge.routes' => ['api.v1.invoices.store' => ['withhold_input' => ['lines.price']]]]);
        $tool = invoiceTool('create_invoice');

        $result = app(ToolRunner::class)->run(callTool($tool, ['customer' => 'Acme', 'lines' => [['item' => 'Chair']]]));

        expect($tool->input->get('lines')->hidden)->toBeTrue()
            ->and($tool->input->get('lines.*.price')->hidden)->toBeTrue()
            ->and($result->structured['errors'])->toHaveKeys(['lines']);
    });

    it('runs the route when nothing withheld is sent', function (): void {
        config(['mcp-bridge.sources.route.withhold_input' => ['discount']]);

        $result = app(ToolRunner::class)->run(callTool(invoiceTool('create_invoice'), ['customer' => 'Acme']));

        expect($result->isError)->toBeFalse()
            ->and($result->structured['data'])->toBe(['customer' => 'Acme']);
    });
});

it('reads an object inside an answer as the JSON it becomes, so nothing in it is missed', function (): void {
    config(['mcp-bridge.security.withhold' => ['address']]);
    $customer = new class(['name' => 'Huda', 'address' => 'Nile St 1', 'api_token' => 'k-1']) extends Model
    {
        protected $guarded = [];
    };
    $line = new class
    {
        public string $sku = 'A';

        public string $password = 'k-2';

        /** @var list<int> */
        public array $sizes = [1, 2, 3];
    };
    config(['mcp-bridge.output.max_items' => 2]);

    $shaped = app(OutputShaper::class)->shape(new SourceResult(200, ['customer' => $customer, 'lines' => collect([$line]), 'total' => 10.0]), definition());

    expect($shaped->structured['data'])->toBe(['customer' => ['name' => 'Huda'], 'lines' => [['sku' => 'A', 'sizes' => [1, 2]]], 'total' => 10.0])
        ->and($shaped->text)->not->toContain('k-1')->not->toContain('k-2')->not->toContain('Nile St 1');
});
