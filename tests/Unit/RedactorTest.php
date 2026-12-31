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

it('masks a tool\'s argument by exact path, a star standing for any list index or map key', function (): void {
    config()->set('mcp-bridge.security.redact', []);
    $sent = [
        'answers' => [['state' => 'met', 'note' => 'a'], ['state' => 'unmet', 'note' => 'b']],
        'by_criterion' => ['A1' => ['state' => 'met', 'note' => 'c']],
        'notes' => 'kept',
        'free' => ['deep' => ['secret' => 'd']],
    ];

    expect(app(Redactor::class)->mask($sent, ['answers.note', 'by_criterion.*.note', 'free.deep']))->toBe([
        'answers' => [['state' => 'met', 'note' => '[redacted]'], ['state' => 'unmet', 'note' => '[redacted]']],
        'by_criterion' => ['A1' => ['state' => 'met', 'note' => '[redacted]']],
        'notes' => 'kept',
        'free' => ['deep' => '[redacted]'],
    ])->and(app(Redactor::class)->mask($sent, ['answers'])['answers'])->toBe('[redacted]');
});

it('masks what is under a name that is a number, which looks like the index of a list', function (): void {
    config()->set('mcp-bridge.security.redact', []);
    $sent = ['lines' => [['name' => 'Pen', '123' => ['note' => 'a', 'kept' => 'b'], '7' => 'c']]];

    expect(app(Redactor::class)->mask($sent, ['lines.123.note', 'lines.7']))
        ->toBe(['lines' => [['name' => 'Pen', '123' => ['note' => '[redacted]', 'kept' => 'b'], '7' => '[redacted]']]]);
});

it('keeps a withheld argument in the audit, which records what was sent', function (): void {
    config()->set('mcp-bridge.security.withhold', ['address']);

    expect(app(Redactor::class)->mask(['address' => 'a']))->toBe(['address' => 'a']);
});
