<?php

declare(strict_types=1);

use Filament\Panel;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Filament\Pages\McpTokens;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\Member;
use Livewire\Livewire;

beforeEach(function (): void {
    Schema::create('members', function ($table): void {
        $table->id();
        $table->string('name');
        $table->string('email');
        $table->string('password');
        $table->string('api_token')->nullable();
        $table->rememberToken();
        $table->timestamps();
    });

    Schema::create('users', function ($table): void {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->timestamps();
    });

    createTokensTable();
    config()->set('auth.providers.users.model', AgentUser::class);
    Gate::define('viewMcpBridge', fn (): bool => true);
});

it('renders the panel in the locale\'s direction and words', function (): void {
    Lang::addLines(['panel.direction' => 'rtl', 'panel.layout.tokens' => 'Jetons'], 'xx', 'mcp-bridge');
    app()->setLocale('xx');

    $member = Member::query()->create(['name' => 'Mia', 'email' => 'mia@example.com', 'password' => 'x']);

    $this->actingAs($member)->get('/mcp-bridge')
        ->assertOk()
        ->assertSee('dir="rtl"', false)
        ->assertSee('lang="xx"', false)
        ->assertSee('Jetons');
});

it('ships an Arabic catalog with every line the English one has, read right to left', function (): void {
    foreach (['panel', 'filament', 'oauth'] as $file) {
        $english = Arr::dot(require __DIR__."/../../resources/lang/en/{$file}.php");
        $arabic = Arr::dot(require __DIR__."/../../resources/lang/ar/{$file}.php");

        expect(array_keys($arabic))->toEqualCanonicalizing(array_keys($english));
    }

    app()->setLocale('ar');
    $member = Member::query()->create(['name' => 'Mia', 'email' => 'mia@example.com', 'password' => 'x']);

    $this->actingAs($member)->get('/mcp-bridge')
        ->assertOk()
        ->assertSee('dir="rtl"', false)
        ->assertSee('lang="ar"', false)
        ->assertSee('الرموز');
});

it('keeps the panel left to right in English', function (): void {
    $member = Member::query()->create(['name' => 'Mia', 'email' => 'mia@example.com', 'password' => 'x']);

    $this->actingAs($member)->get('/mcp-bridge')
        ->assertOk()
        ->assertSee('dir="ltr"', false)
        ->assertSee('lang="en"', false);
});

it('renders the Filament tokens page from the locale\'s lines', function (): void {
    Lang::addLines(['filament.tokens.title' => 'Jetons MCP'], 'xx', 'mcp-bridge');
    app()->setLocale('xx');

    $user = AgentUser::query()->create(['name' => 'Owner', 'email' => 'owner@example.com', 'password' => 'x']);

    Livewire::actingAs($user)->test(McpTokens::class)->assertSee('Jetons MCP');
})->skip(! class_exists(Panel::class), 'filament/filament is not installed');
