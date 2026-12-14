<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use KayedSpace\McpBridge\Contracts\GrantsMcpScopes;
use KayedSpace\McpBridge\Manifest\ManifestCompiler;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Server\GeneratedServer;
use KayedSpace\McpBridge\Tests\Fixtures\PassportAgentUser;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Passport\Passport;
use Laravel\Passport\PassportServiceProvider;

/**
 * The OAuth path end to end: a Passport token holding only `mcp:use`, through
 * `auth:api` on the endpoint, as laravel/mcp's OAuth flow issues it.
 */
beforeEach(function (): void {
    // Passport's guard builds its resource server, and so needs a key pair,
    // even when a test signs the user in directly.
    $key = openssl_pkey_new(['private_key_bits' => 2048]);
    openssl_pkey_export($key, $private);
    config([
        'passport.private_key' => $private,
        'passport.public_key' => openssl_pkey_get_details($key)['key'],
    ]);

    app()->register(PassportServiceProvider::class);

    config([
        'mcp-bridge.mode' => 'opt-in',
        'auth.guards.api' => ['driver' => 'passport', 'provider' => 'users'],
        'mcp-bridge.security.guards' => ['mcp-bridge', 'api'],
    ]);

    // A second endpoint for the default server, behind Passport's guard
    // rather than the package's: its path names no configured server.
    Mcp::web('mcp-oauth', GeneratedServer::class)->middleware(['auth:api']);

    Gate::define('run-reports', fn (): bool => true);

    defineApiRoutes();
    app(ManifestRepository::class)->write(app(ManifestCompiler::class)->compile()->definitions);
});

/** @return list<string> */
function oauthToolNames(): array
{
    $response = test()->postJson('/mcp-oauth', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/list',
        'params' => ['_meta' => [
            'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
            'io.modelcontextprotocol/clientCapabilities' => [],
            'io.modelcontextprotocol/clientInfo' => ['name' => 'pest', 'version' => '1.0.0'],
        ]],
    ], ['MCP-Protocol-Version' => '2026-07-28', 'Mcp-Method' => 'tools/list']);

    $response->assertOk();

    return array_column($response->json('result.tools') ?? [], 'name');
}

function personHolds(?array $scopes): void
{
    app()->instance(GrantsMcpScopes::class, new class($scopes) implements GrantsMcpScopes
    {
        public function __construct(private ?array $scopes) {}

        public function for(Authenticatable $user, string $server): ?array
        {
            return $this->scopes;
        }
    });
}

it('refuses an OAuth caller to the endpoint without a token', function (): void {
    test()->postJson('/mcp-oauth', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])->assertUnauthorized();
});

it('serves an mcp:use token no scoped tool until the person is asked', function (): void {
    Passport::actingAs(new PassportAgentUser, ['mcp:use']);

    expect(oauthToolNames())->toContain('list_courses')->not->toContain('list_reports');
});

it('serves an mcp:use token what the person holds', function (): void {
    personHolds(['reports:read']);
    Passport::actingAs(new PassportAgentUser, ['mcp:use']);

    expect(oauthToolNames())->toContain('list_reports');
});

it('refuses an OAuth user the accessMcp gate has not turned on, whatever they hold', function (): void {
    personHolds(['*']);
    Gate::define('accessMcp', fn (Authenticatable $user): bool => $user->getAuthIdentifier() === 2);
    Passport::actingAs(new PassportAgentUser(1), ['mcp:use']);

    expect(oauthToolNames())->toBe([]);
});
