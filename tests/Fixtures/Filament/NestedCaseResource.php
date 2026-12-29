<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Tests\Fixtures\Filament;

use Filament\Resources\ParentResourceRegistration;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\CaseResource\ListCases;
use KayedSpace\McpBridge\Tests\Fixtures\Filament\NestedCaseResource\ViewNestedCase;

/** The same entries under a parent, whose key the panel carries in the URL and a tool call does not. */
class NestedCaseResource extends CaseResource
{
    protected static ?string $slug = 'nested-cases';

    public static function getParentResourceRegistration(): ?ParentResourceRegistration
    {
        return StackedCaseResource::asParent()->relationship('replies')->inverseRelationship('ticket');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCases::route('/'),
            'view' => ViewNestedCase::route('/{record}'),
        ];
    }
}
