<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use KayedSpace\McpBridge\Execution\ToolRunner;
use KayedSpace\McpBridge\Facades\McpBridge;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Models\McpAuditEntry;
use KayedSpace\McpBridge\Tests\Fixtures\InvoiceController;

beforeEach(function (): void {
    config(['mcp-bridge.mode' => 'opt-in', 'mcp-bridge.security.redact' => []]);
    createAuditTable();
    $this->withoutDefer();

    Route::post('api/v1/invoices', [InvoiceController::class, 'store'])->name('api.v1.invoices.store');
});

it('masks what the attribute, the file and the provider name in the audit only, read when called', function (): void {
    $tool = toolNamed('create_invoice', app(ManifestCompiler::class)->compile());

    config(['mcp-bridge.routes' => ['api.v1.invoices.store' => ['audit_mask' => ['discount']]]]);
    McpBridge::routes(['api.v1.invoices.store' => ['audit_mask' => ['lines.*.price']]]);

    $sent = ['customer' => 'Acme', 'discount' => 5, 'lines' => [['item' => 'Chair', 'price' => 10]]];
    $result = app(ToolRunner::class)->run(callTool($tool, $sent));

    expect(McpAuditEntry::query()->sole()->arguments)->toBe([
        'customer' => '[redacted]',
        'discount' => '[redacted]',
        'lines' => [['item' => 'Chair', 'price' => '[redacted]']],
    ])->and($result->structured['data'])->toBe($sent);
});

it('adds no field for an attribute that masks a path the rules do not describe', function (): void {
    $tool = toolNamed('create_invoice', app(ManifestCompiler::class)->compile());

    expect($tool->input->get('lines.*.memo'))->toBeNull()
        ->and($tool->auditMask)->toBe(['customer', 'lines.*.memo']);
});

it('masks a refused call\'s arguments too', function (): void {
    $tool = toolNamed('create_invoice', app(ManifestCompiler::class)->compile());

    app(ToolRunner::class)->run(callTool($tool, ['customer' => 'Acme', 'note' => 'withheld']));

    expect(McpAuditEntry::query()->sole()->arguments)->toBe(['customer' => '[redacted]', 'note' => 'withheld']);
});
