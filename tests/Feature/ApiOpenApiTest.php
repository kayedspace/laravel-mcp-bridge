<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Scramble;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Http\Controllers\ApiActivityController;
use KayedSpace\McpBridge\Http\Controllers\ApiConnectionsController;
use KayedSpace\McpBridge\Http\Controllers\ApiTokensController;

it('describes its answers to an OpenAPI generator: lists of typed objects, string ids, date-time dates', function (): void {
    // The columns a generator reads a Passport token's types from.
    Schema::create('oauth_access_tokens', function (Blueprint $table): void {
        $table->char('id', 80)->primary();
        $table->unsignedBigInteger('user_id')->nullable();
        $table->unsignedBigInteger('client_id');
        $table->text('scopes')->nullable();
        $table->boolean('revoked');
        $table->timestamps();
        $table->dateTime('expires_at')->nullable();
    });

    Route::prefix('probe/api')->group(function (): void {
        Route::get('tokens', [ApiTokensController::class, 'index']);
        Route::get('connections', [ApiConnectionsController::class, 'index']);
        Route::get('activity', [ApiActivityController::class, 'index']);
    });
    Scramble::routes(fn (LaravelRoute $route): bool => str_starts_with($route->uri, 'probe/api'));

    $document = app(Generator::class)();
    $schemas = $document['components']['schemas'];
    $list = fn (string $path): array => $document['paths']["/{$path}"]['get']['responses'][200]['content']['application/json']['schema']['properties']['data'];

    expect($list('probe/api/tokens'))->toBe(['type' => 'array', 'items' => ['$ref' => '#/components/schemas/McpTokenResource']])
        ->and($list('probe/api/connections')['type'])->toBe('array')
        ->and($list('probe/api/activity')['type'])->toBe('array')
        ->and($schemas['McpTokenResource']['properties']['id'])->toHaveKey('type')
        ->and($schemas['McpActivityResource']['properties']['id'])->toHaveKey('type')
        ->and($schemas['McpActivityResource']['properties']['duration_ms'])->toHaveKey('type')
        ->and($schemas['McpActivityResource']['properties']['error_code'])->toHaveKey('type')
        ->and($schemas['McpConnectionResource']['properties']['id'])->toBe(['type' => 'string']);

    // What an older Scramble reads of a typed property differs.
    if (version_compare((string) InstalledVersions::getPrettyVersion('dedoc/scramble'), '0.13.50', '>=')) {
        expect($schemas['McpTokenResource']['properties']['id'])->toBe(['type' => 'integer'])
            ->and($schemas['McpActivityResource']['properties']['duration_ms'])->toBe(['type' => 'integer'])
            ->and($schemas['McpTokenResource']['properties']['created_at']['format'])->toBe('date-time')
            ->and($schemas['McpConnectionResource']['properties']['expires_at'])->toBe(['type' => ['string', 'null'], 'format' => 'date-time']);
    }
})->skip(! class_exists(Generator::class), 'dedoc/scramble is not installed');
