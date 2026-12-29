<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Dedoc\Scramble\Generator;
use Dedoc\Scramble\Infer\Configuration\DefinitionMatcher;
use Dedoc\Scramble\Scramble;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Http\Controllers\ApiActivityController;
use KayedSpace\McpBridge\Http\Controllers\ApiConnectionsController;
use KayedSpace\McpBridge\Http\Controllers\ApiTokensController;

/** By the normalised version: the pretty one starts with a `v`, which compares as older than any number. */
function scrambleIsAtLeast(string $version): bool
{
    return version_compare((string) InstalledVersions::getVersion('dedoc/scramble'), $version, '>=');
}

/**
 * The token API under a prefix Scramble documents, with the columns it reads
 * a Passport token's types from.
 */
function documentTokenApi(): void
{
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
}

it('describes its answers to an OpenAPI generator: lists of typed objects, string ids, date-time dates', function (): void {
    documentTokenApi();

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
    if (scrambleIsAtLeast('0.13.50')) {
        expect($schemas['McpTokenResource']['properties']['id'])->toBe(['type' => 'integer'])
            ->and($schemas['McpActivityResource']['properties']['duration_ms'])->toBe(['type' => 'integer'])
            ->and($schemas['McpTokenResource']['properties']['created_at']['format'])->toBe('date-time')
            ->and($schemas['McpConnectionResource']['properties']['expires_at'])->toBe(['type' => ['string', 'null'], 'format' => 'date-time'])
            ->and($schemas['McpConnectionResource']['properties']['connection_expires_at'])->toBe(['type' => ['string', 'null'], 'format' => 'date-time']);
    }
})->skip(! class_exists(Generator::class), 'dedoc/scramble is not installed');

it('describes them as fully to a generator that reads the package from vendor, where only what is declared is read', function (): void {
    // An application's tables, which a generator reads the models' column types from.
    createTokensTable();
    createAuditTable();
    documentTokenApi();

    // Scramble reads a class under vendor by reflection, never its source,
    // so a list it types from the method's body here is `array<string>`
    // there. Said of the package's own classes, this is that reading.
    Scramble::infer()->configure()->buildDefinitionsUsingReflectionFor([new class implements DefinitionMatcher
    {
        public function matches(string $class): bool
        {
            return str_starts_with($class, 'KayedSpace\\McpBridge\\') && ! str_starts_with($class, 'KayedSpace\\McpBridge\\Tests\\');
        }
    }]);

    $document = app(Generator::class)();
    $schemas = $document['components']['schemas'];
    $answer = fn (string $path): array => $document['paths']["/{$path}"]['get']['responses'][200]['content']['application/json']['schema']['properties'];
    $listOf = fn (string $resource): array => ['type' => 'array', 'items' => ['$ref' => "#/components/schemas/{$resource}"]];
    $date = ['type' => ['string', 'null'], 'format' => 'date-time'];

    expect($answer('probe/api/tokens')['data'])->toBe($listOf('McpTokenResource'))
        ->and($answer('probe/api/tokens')['meta']['properties'])->toBe([
            'scopes' => ['type' => 'array', 'items' => ['type' => 'string']],
            'issue' => ['type' => 'boolean'],
        ])
        ->and($answer('probe/api/connections')['data'])->toBe($listOf('McpConnectionResource'))
        ->and($answer('probe/api/activity')['data'])->toBe($listOf('McpActivityResource'))
        ->and($schemas['McpTokenResource']['properties']['scopes'])->toBe(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($schemas['McpConnectionResource']['properties']['scopes'])->toBe(['type' => 'array', 'items' => ['type' => 'string']])
        ->and($schemas['McpConnectionResource']['properties']['client'])->toBe(['type' => ['string', 'null']])
        ->and($schemas['McpConnectionResource']['properties']['last_used_at'])->toBe($date)
        ->and($schemas['McpConnectionResource']['properties']['connection_expires_at'])->toBe($date)
        ->and($schemas['McpActivityResource']['properties']['duration_ms'])->toBe(['type' => 'integer']);
})->skip(
    ! class_exists(Generator::class) || ! scrambleIsAtLeast('0.13.50'),
    'dedoc/scramble 0.13.50 or newer is not installed',
);
