<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use KayedSpace\McpBridge\Doctor\Checkup;
use KayedSpace\McpBridge\Doctor\Diagnostics\CacheStoreIsShared;
use KayedSpace\McpBridge\Doctor\Diagnostics\GuardsAreDefined;
use KayedSpace\McpBridge\Doctor\Diagnostics\KillSwitchIsClear;
use KayedSpace\McpBridge\Doctor\Diagnostics\ManifestIsCurrent;
use KayedSpace\McpBridge\Doctor\Diagnostics\StdioActorResolves;
use KayedSpace\McpBridge\Doctor\Diagnostics\TablesExist;
use KayedSpace\McpBridge\Http\Middleware\EnsureMcpAccess;
use KayedSpace\McpBridge\Security\KillSwitch;
use KayedSpace\McpBridge\Security\ScopeRepository;
use KayedSpace\McpBridge\Tests\Fixtures\AgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\UuidAgentUser;
use Laravel\Doctor\Doctor;
use Laravel\Doctor\Results\Status;
use Laravel\Passport\Bridge\ScopeRepository as PassportScopeRepository;

it('registers its checks with laravel/doctor, in one group, under the package name', function (): void {
    $registered = app(Doctor::class)->registered();

    expect($registered)->toContain(GuardsAreDefined::class, TablesExist::class, KillSwitchIsClear::class)
        ->and(app(GuardsAreDefined::class)->group)->toBe('mcp-bridge')
        ->and(app(GuardsAreDefined::class)->package())->toBe('kayedspace/laravel-mcp-bridge');
});

it('passes and fails on the same facts mcp-bridge:doctor prints', function (): void {
    expect(app(GuardsAreDefined::class)->check()->status)->toBe(Status::Pass);

    config()->set('auth.guards.mcp-bridge', null);

    $result = app(GuardsAreDefined::class)->check();

    expect($result->status)->toBe(Status::Fail)
        ->and($result->summary)->toContain('Guard [mcp-bridge]')
        ->and($result->remediation)->toContain('config/auth.php');
});

it('checks each guard of a middleware that names several', function (): void {
    config()->set('mcp-bridge.servers.default.middleware', ['auth:mcp-bridge,api']);
    config()->set('auth.guards.api', ['driver' => 'session', 'provider' => 'users']);

    expect(app(GuardsAreDefined::class)->check()->status)->toBe(Status::Pass);

    config()->set('auth.guards.api', null);

    expect(app(GuardsAreDefined::class)->check()->summary)->toContain('Guard [api]')->not->toContain('Guard [mcp-bridge]');
});

it('fails a server\'s OAuth sign-in until Passport is set up to follow it', function (): void {
    config()->set('mcp-bridge.servers.ops.oauth', ['login' => '/staff/login']);

    expect(app(GuardsAreDefined::class)->check()->remediation)->toContain('set servers.ops.oauth.guard');

    config()->set('mcp-bridge.servers.ops.oauth', ['guard' => 'staff']);

    expect(app(GuardsAreDefined::class)->check()->remediation)->toContain('[staff] guard is not defined');

    config()->set('auth.guards.staff', ['driver' => 'session', 'provider' => 'users']);
    config()->set('passport.guard', 'web');

    expect(app(GuardsAreDefined::class)->check()->remediation)->toContain('set passport.guard to null');

    config()->set('passport.guard', null);

    expect(app(GuardsAreDefined::class)->check()->remediation)->toContain('passport.middleware');

    config()->set('passport.middleware', [EnsureMcpAccess::class]);

    expect(app(GuardsAreDefined::class)->check()->status)->toBe(Status::Pass);

    app()->bind(PassportScopeRepository::class, PassportScopeRepository::class);

    expect(app(GuardsAreDefined::class)->check()->remediation)->toContain(ScopeRepository::class);
});

it('fails on a cache store workers do not share, and on a missing table', function (): void {
    config()->set('cache.default', 'array');

    expect(app(CacheStoreIsShared::class)->check()->status)->toBe(Status::Fail);

    $tables = app(TablesExist::class)->check();

    expect($tables->status)->toBe(Status::Fail)
        ->and($tables->remediation)->toBe('run migrate');
});

it('reports a switched-off tool as a notice and stdio off as skipped', function (): void {
    createKillsTable();

    expect(app(KillSwitchIsClear::class)->check()->status)->toBe(Status::Pass);

    app(KillSwitch::class)->kill('tool:purge_courses');

    $result = app(KillSwitchIsClear::class)->check();

    expect($result->status)->toBe(Status::Notice)
        ->and($result->summary)->toContain('purge_courses')
        ->and(app(StdioActorResolves::class)->check()->status)->toBe(Status::Skip);
});

it('reads the manifest the way the runtime does', function (): void {
    expect(app(ManifestIsCurrent::class)->check()->status)->toBe(Status::Pass);
});

it('appears in php artisan doctor beside the framework checks', function (): void {
    Schema::create('mcp_bridge_tokens', fn ($table) => $table->id());
    createAuditTable();
    createKillsTable();
    config()->set('cache.default', 'file');

    $this->artisan('doctor', ['--only' => 'kayedspace/laravel-mcp-bridge', '--format' => 'json'])
        ->expectsOutputToContain('MCP server guards are defined')
        ->assertSuccessful();
});

it('reports a token owner column that cannot hold the users\' keys', function (): void {
    config()->set('auth.providers.users.model', AgentUser::class);
    createTokensTable();

    expect(app(Checkup::class)->ownerKeyType()?->ok)->toBeTrue();

    // Users keyed by uuid, and the integer column the tables are made with.
    config()->set('auth.providers.users.model', UuidAgentUser::class);
    $check = app(Checkup::class)->ownerKeyType();

    expect($check?->ok)->toBeFalse()
        ->and($check?->detail)->toContain('UuidAgentUser keys are uuid')
        ->and($check?->detail)->toContain('database.morph_key_type to uuid');

    // What the setting does on an empty table.
    config()->set('mcp-bridge.database.morph_key_type', 'uuid');
    (require __DIR__.'/../../database/migrations/2026_12_14_000000_set_mcp_bridge_owner_key_type.php')->up();

    expect(app(Checkup::class)->ownerKeyType()?->ok)->toBeTrue();
});

it('says nothing of the owner column when the guard\'s users are not models', function (): void {
    createTokensTable();
    config()->set('auth.providers.users.model', null);

    expect(app(Checkup::class)->ownerKeyType())->toBeNull();
});
