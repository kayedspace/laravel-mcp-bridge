<?php

declare(strict_types=1);

use KayedSpace\McpBridge\Audit\Redactor;

it('withholds a name exactly, where redaction takes every key that contains it', function (): void {
    $output = ['address' => 'a', 'billing_address' => 'b', 'customer.address' => 'c', 'nested' => ['address' => 'd', 'ip_address' => 'e']];

    config()->set('mcp-bridge.security.redact', []);
    config()->set('mcp-bridge.security.withhold', ['address']);

    expect(app(Redactor::class)->remove($output))->toBe(['billing_address' => 'b', 'nested' => ['ip_address' => 'e']]);

    config()->set('mcp-bridge.security.withhold', []);
    config()->set('mcp-bridge.security.redact', ['address']);

    expect(app(Redactor::class)->remove($output))->toBe(['nested' => []]);
});

it('keeps a withheld argument in the audit, which records what was sent', function (): void {
    config()->set('mcp-bridge.security.withhold', ['address']);

    expect(app(Redactor::class)->mask(['address' => 'a']))->toBe(['address' => 'a']);
});
