<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Validation\Rule;
use KayedSpace\McpBridge\Enums\FieldType;
use KayedSpace\McpBridge\Enums\WireIn;
use KayedSpace\McpBridge\Schema\RuleMapper;
use KayedSpace\McpBridge\Tests\Fixtures\CourseStatus;

function mapper(): RuleMapper
{
    return new RuleMapper(new Repository([]), new Container);
}

it('reads the type, the requirement and the bounds', function (): void {
    $field = mapper()->map('per_page', 'required|integer|min:1|max:100', WireIn::Query);

    expect($field->type)->toBe(FieldType::Integer)
        ->and($field->required)->toBeTrue()
        ->and($field->min)->toBe(1)
        ->and($field->max)->toBe(100)
        ->and($field->wire?->name)->toBe('per_page');
});

it('requires a present field while preserving its type and nullability', function (): void {
    $field = mapper()->map('choices', ['present', 'nullable', 'list'], WireIn::Body);
    $optional = mapper()->map('choices', ['sometimes', 'present', 'list'], WireIn::Body);

    expect($field->required)->toBeTrue()
        ->and($field->nullable)->toBeTrue()
        ->and($field->type)->toBe(FieldType::Array)
        ->and($field->min)->toBeNull()
        ->and($optional->required)->toBeFalse();
});

it('reads sometimes as not required, nullable as nullable, and a decimal as a number', function (): void {
    $field = mapper()->map('price', ['sometimes', 'required', 'nullable', 'decimal:2', 'between:0,99.5'], WireIn::Body);

    expect($field->required)->toBeFalse()
        ->and($field->nullable)->toBeTrue()
        ->and($field->type)->toBe(FieldType::Number)
        ->and($field->min)->toBe(0.0)
        ->and($field->max)->toBe(99.5);
});

it('reads formats, enums and patterns', function (): void {
    expect(mapper()->map('email', 'email', WireIn::Body)->format)->toBe('email')
        ->and(mapper()->map('status', 'in:draft,published', WireIn::Body)->enum)->toBe(['draft', 'published'])
        ->and(mapper()->map('status', [Rule::in(['a', 'b'])], WireIn::Body)->enum)->toBe(['a', 'b'])
        ->and(mapper()->map('status', [Rule::enum(CourseStatus::class)], WireIn::Body)->enum)->toBe(['draft', 'published', 'archived'])
        ->and(mapper()->map('slug', 'regex:/^[a-z-]+$/', WireIn::Body)->pattern)->toBe('^[a-z-]+$');
});

it('keeps what a schema cannot say as prose rather than dropping or guessing it', function (): void {
    $field = mapper()->map('ends_on', 'date|after:starts_on|required_if:recurring,true', WireIn::Body);

    expect($field->format)->toBe('date')
        ->and($field->unexpressible)->toBe(['it must be after starts_on', 'it is required when recurring is true']);
});

it('says a rule naming another field in words, by the name an agent sends it as', function (string $rule, string $words): void {
    expect(mapper()->map('ends_on', $rule, WireIn::Body)->unexpressible)->toBe([$words]);
})->with([
    ['after_or_equal:starts_on', 'it must be on or after starts_on'],
    ['before:today', 'it must be before today'],
    ['before_or_equal:2027-01-01', 'it must be on or before 2027-01-01'],
    ['date_equals:starts_on', 'it must be the same date as starts_on'],
    ['same:email', 'it must match email'],
    ['different:email', 'it must differ from email'],
    ['gt:min_price', 'it must be greater than min_price'],
    ['gte:10', 'it must be at least 10'],
    ['lt:max_price', 'it must be less than max_price'],
    ['lte:max_price', 'it must be at most max_price'],
    ['required_unless:kind,draft,archived', 'it is required unless kind is draft or archived'],
    ['required_with:phone,email', 'it is required when phone or email is sent'],
    ['required_with_all:phone,email', 'it is required when phone and email are all sent'],
    ['required_without:phone', 'it is required when phone is left out'],
    ['required_without_all:phone,email', 'it is required when phone and email are all left out'],
    ['required_if_accepted:terms', 'it is required when terms is accepted'],
    ['prohibited_if:kind,free', 'it must be left out when kind is free'],
    ['prohibited_unless:kind,paid', 'it must be left out unless kind is paid'],
    ['prohibits:phone', 'when it is sent, phone must be left out'],
    ['in_array:choices.*', 'it must be one of the values of choices'],
    ['confirmed', 'it must match ends_on_confirmation'],
    ['date_format:Y-m-d', 'it must be written in the format Y-m-d'],
]);

it('names the other field by its label and never by a Livewire state path', function (): void {
    $form = mapper()->withLabels(['effective_from' => 'Effective from', 'kind' => 'Kind.'], 'data.');

    expect($form->map('until', 'after_or_equal:mountedActions.0.data.effective_from', WireIn::Body)->unexpressible)->toBe(['it must be on or after Effective from'])
        ->and($form->map('until', 'after:data.effective_from|required_if:data.kind,paid', WireIn::Body)->unexpressible)->toBe(['it must be after Effective from', 'it is required when Kind is paid'])
        ->and($form->map('until', 'after_or_equal:mountedActions.2.data.ends_on', WireIn::Body)->unexpressible)->toBe(['it must be on or after ends_on']);
});

it('falls back to the general words when a rule naming another field names none', function (): void {
    expect(mapper()->map('ends_on', 'after|required_if:recurring', WireIn::Body)->unexpressible)->toBe(['further checks run when it is sent']);
});

it('nests a query path in brackets on the wire and leaves a body path alone', function (): void {
    expect(mapper()->map('filter.status', 'string', WireIn::Query)->wire?->name)->toBe('filter[status]')
        ->and(mapper()->map('address.city', 'string', WireIn::Body)->wire?->name)->toBe('address.city');
});

it('types a wildcard member rather than the list, and the list from its rule', function (): void {
    expect(mapper()->map('tags', 'list', WireIn::Body)->type)->toBe(FieldType::Array)
        ->and(mapper()->map('tags.*', 'string|max:20', WireIn::Body)->type)->toBe(FieldType::String)
        ->and(mapper()->map('meta', 'array', WireIn::Body)->type)->toBe(FieldType::Object);
});

it('says a rule object in plain words and never names its class', function (): void {
    $field = mapper()->map('code', [Rule::unique('orders'), Rule::exists('orders'), Rule::notIn(['a', 'b']), fn () => null, fn () => null], WireIn::Body);

    expect($field->unexpressible)->toBe([
        'it must not be taken already',
        'it must be an existing one',
        'it must not be one of a, b',
        'further checks run when it is sent',
    ]);
});
