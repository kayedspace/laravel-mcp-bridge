<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use KayedSpace\McpBridge\Contracts\AuthorizesTools;
use KayedSpace\McpBridge\Contracts\GrantsMcpScopes;
use KayedSpace\McpBridge\Lint\Linter;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Security\OAuthServers;
use KayedSpace\McpBridge\Security\TokenScopes;
use KayedSpace\McpBridge\Tests\Fixtures\Commands\AbilityOnlyStats;
use KayedSpace\McpBridge\Tests\Fixtures\LevelsController;
use KayedSpace\McpBridge\Tests\Fixtures\OAuthUser;
use KayedSpace\McpBridge\Tests\Fixtures\SanctumAgentUser;
use KayedSpace\McpBridge\Tests\Fixtures\TokenUser;
use Laravel\Sanctum\PersonalAccessToken;

/** A person-level answer the test can change between two calls. */
function grants(?array $answer): object
{
    $grants = new class implements GrantsMcpScopes
    {
        /** @var list<string>|null */
        public ?array $answer = null;

        /** @var list<string> */
        public array $asked = [];

        public function for(Authenticatable $user, string $server): ?array
        {
            $this->asked[] = $server;

            return $this->answer;
        }
    };

    $grants->answer = $answer;
    app()->instance(GrantsMcpScopes::class, $grants);

    return $grants;
}

function defineLevelRoutes(): void
{
    Route::get('api/levels', [LevelsController::class, 'index']);
    Route::get('api/levels/recount', [LevelsController::class, 'recount']);
    Route::post('api/levels', [LevelsController::class, 'store']);
    Route::get('api/levels/own', [LevelsController::class, 'own']);
}

beforeEach(function (): void {
    config(['mcp-bridge.mode' => 'opt-in']);
    Gate::define('run-reports', fn ($user): bool => true);
});

describe('security.default_scopes', function (): void {
    it('gives a tool that declares no scope the read or write one, from its compiled safety', function (): void {
        config(['mcp-bridge.security.default_scopes' => ['read' => 'mcp:read', 'write' => 'mcp:write']]);
        defineLevelRoutes();
        $result = app(ManifestCompiler::class)->compile();

        expect(toolNamed('levels_index', $result)->authority->scopes)->toBe(['mcp:read'])
            ->and(toolNamed('levels_recount', $result)->authority->scopes)->toBe(['mcp:write'])
            ->and(toolNamed('levels_store', $result)->authority->scopes)->toBe(['mcp:write'])
            ->and(toolNamed('levels_own', $result)->authority->scopes)->toBe(['levels:own'])
            ->and(toolNamed('levels_index', $result)->description)->toContain('Requires the scope mcp:read.');
    });

    it('changes nothing while unset', function (): void {
        defineLevelRoutes();

        expect(toolNamed('levels_index', app(ManifestCompiler::class)->compile())->authority->scopes)->toBe([]);
    });

    it('never stands in for the scope a command must declare itself', function (): void {
        config([
            'mcp-bridge.security.default_scopes' => ['read' => 'mcp:read', 'write' => 'mcp:write'],
            'mcp-bridge.sources.command.enabled' => true,
        ]);
        app(Kernel::class)->registerCommand(app(AbilityOnlyStats::class));

        $result = app(ManifestCompiler::class)->compile();

        expect($result->refusals['command:stats:ability-only'][0]->code ?? null)->toBe('MCP_BRIDGE_SOURCE_REFUSED');
    });

    it('refuses the tools it would have scoped when it cannot be read, and lint says so', function (): void {
        config(['mcp-bridge.security.default_scopes' => ['read' => 'mcp:read']]);
        defineLevelRoutes();

        $result = app(ManifestCompiler::class)->compile();
        $findings = collect(app(Linter::class)->lint())->where('code', 'MCP_BRIDGE_INVALID_DEFAULT_SCOPES');

        expect($result->names())->not->toContain('levels_index')
            ->and($result->names())->toContain('levels_own')
            ->and($findings)->not->toBeEmpty()
            ->and($findings->first()->level)->toBe('error');
    });
});

describe('GrantsMcpScopes', function (): void {
    it('holds a scope only when the token and the person both hold it, asked at every call', function (): void {
        $person = grants(['reports:*']);
        $gate = app(AuthorizesTools::class);
        $report = toolNamed('list_reports');
        $actor = new TokenUser(['reports:read']);

        expect($gate->check(callTool($report, actor: $actor)))->toBeNull();

        // Lowering the person's level narrows the live token at the next call.
        $person->answer = [];

        expect($gate->check(callTool($report, actor: $actor))?->errorCode)->toBe('MCP_BRIDGE_SCOPE')
            ->and($gate->visible($report, $actor))->toBeFalse()
            ->and($person->asked)->each->toBe($report->server);
    });

    it('lets the token decide alone when the person answer is null', function (): void {
        grants(null);

        expect(app(AuthorizesTools::class)->check(callTool(toolNamed('list_reports'), actor: new TokenUser(['reports:read']))))->toBeNull();
    });

    it('lets a token holding only mcp:use hold what the person holds, and nothing without an answer', function (): void {
        $report = toolNamed('list_reports');
        $gate = app(AuthorizesTools::class);
        $oauth = new OAuthUser(['mcp:use']);

        expect($gate->check(callTool($report, actor: $oauth))?->errorCode)->toBe('MCP_BRIDGE_SCOPE');

        $person = grants(null);
        expect($gate->check(callTool($report, actor: $oauth))?->errorCode)->toBe('MCP_BRIDGE_SCOPE');

        $person->answer = ['reports:read'];
        expect($gate->check(callTool($report, actor: $oauth)))->toBeNull();

        $person->answer = ['courses:read'];
        expect($gate->check(callTool($report, actor: $oauth))?->errorCode)->toBe('MCP_BRIDGE_SCOPE');
    });

    it('lets a token bound to its server still hold what the person holds', function (): void {
        grants(['reports:read']);

        expect(app(AuthorizesTools::class)->check(callTool(toolNamed('list_reports'), actor: new OAuthUser(['mcp:use', OAuthServers::SCOPE.'default']))))->toBeNull();
    });

    it('reads a Sanctum token\'s abilities to decide whether it holds only mcp:use', function (): void {
        grants(['reports:read']);
        $actor = (new SanctumAgentUser)->withAccessToken(new PersonalAccessToken(['abilities' => ['mcp:use']]));

        expect(app(AuthorizesTools::class)->check(callTool(toolNamed('list_reports'), actor: $actor)))->toBeNull();
    });

    it('keeps a wildcard token bounded by the person, without delegating', function (): void {
        grants(['reports:read']);
        $gate = app(AuthorizesTools::class);

        expect($gate->check(callTool(toolNamed('list_reports'), actor: new TokenUser(['*']))))->toBeNull()
            ->and(app(TokenScopes::class)->holds(new TokenUser(['*']), ['courses:read']))->toBeFalse()
            ->and(app(TokenScopes::class)->holds(new TokenUser(['reports:read', 'mcp:use']), ['reports:write']))->toBeFalse();
    });

    it('asks about the connection\'s own server for a resource, which names none', function (): void {
        $person = grants(['reports:read']);

        expect(app(TokenScopes::class)->holds(new TokenUser(['reports:read']), ['reports:read'], 'resource'))->toBeTrue()
            ->and($person->asked)->toBe(['default']);

        $person->answer = [];

        expect(app(TokenScopes::class)->holds(new TokenUser(['reports:read']), ['reports:read'], 'resource'))->toBeFalse();
    });
});
