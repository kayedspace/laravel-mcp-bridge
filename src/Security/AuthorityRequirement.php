<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Security;

use Illuminate\Config\Repository;
use KayedSpace\McpBridge\Data\Authority;
use KayedSpace\McpBridge\Data\Declared;
use KayedSpace\McpBridge\Data\Refusal;
use KayedSpace\McpBridge\Data\Safety;
use KayedSpace\McpBridge\Data\ToolCandidate;

/**
 * The rule that a source other than HTTP routes may only be exposed with
 * authority of its own.
 *
 * A route arrives wrapped in middleware, a guard and usually a policy, and a
 * tool call inherits all of it. A command, job, action or model declares no
 * protection, and its implicit identity is the server operator, so inheriting
 * that would be privilege escalation by design.
 *
 * It lives here rather than in the compiler because the lint has to report
 * exactly what the compiler refuses: one rule, one place, two readers.
 */
class AuthorityRequirement
{
    public function __construct(protected Repository $config) {}

    /** @return list<Refusal> */
    public function refusals(string $sourceKey, ToolCandidate $candidate): array
    {
        // Before the source check, because `deny` is not about where a tool
        // came from. A destructive route is the case it most needs to cover,
        // and a route is exactly what the source check waves through.
        if ($this->denied($candidate)) {
            return [Refusal::destructiveDenied($candidate->id)];
        }

        if (! $this->applies($sourceKey)) {
            return [];
        }

        // Asked without the safety, so neither a default scope nor a parent's
        // or trait's guard counts: the rule is that the code declares its own
        // authority, and a setting or a base class is not the code saying so.
        return $this->authority($candidate)->isDeclared()
            ? []
            : [Refusal::missingAuthority($candidate->id)];
    }

    /**
     * `security.default_scopes` set but unreadable refuses every tool it
     * would have scoped. Served, those tools would ask for no scope at all,
     * which is the opposite of what setting it meant.
     *
     * @return list<Refusal>
     */
    public function defaultScopeRefusals(ToolCandidate $candidate): array
    {
        if (($candidate->declared ?? new Declared)->scopes !== [] || $this->defaultScopes() !== false) {
            return [];
        }

        return [Refusal::invalidDefaultScopes($candidate->id)];
    }

    /**
     * `read` and `write`, null when unset, false when set and unreadable.
     *
     * @return array{read: string, write: string}|false|null
     */
    protected function defaultScopes(): array|false|null
    {
        $scopes = $this->config->get('mcp-bridge.security.default_scopes');

        if ($scopes === null) {
            return null;
        }

        $read = is_array($scopes) ? ($scopes['read'] ?? null) : null;
        $write = is_array($scopes) ? ($scopes['write'] ?? null) : null;

        return is_string($read) && $read !== '' && is_string($write) && $write !== ''
            ? ['read' => $read, 'write' => $write]
            : false;
    }

    /**
     * `destructive => deny` means no agent gets a destructive tool here, so
     * the candidate is never exposed rather than exposed behind a handshake.
     *
     * The configuration has always offered this value and the code only ever
     * tested for `confirm`, so setting the strictest of the three produced
     * the weakest behaviour of the three: destructive tools exposed with no
     * confirmation at all.
     */
    protected function denied(ToolCandidate $candidate): bool
    {
        return $candidate->safety?->destructive === true
            && $this->config->string('mcp-bridge.security.destructive', 'confirm') === 'deny';
    }

    protected function applies(string $sourceKey): bool
    {
        return $sourceKey !== 'route'
            && $this->config->boolean('mcp-bridge.security.require_scope_for_non_http', true);
    }

    /**
     * What the declaration grants, plus the confirmation the configuration
     * asks for. A DELETE route is destructive by inference, and the global
     * setting decides whether that alone needs confirming; #[McpConfirm] asks
     * for it regardless.
     *
     * Given the compiled safety, a tool that declares no scope gets the read
     * or write one from `security.default_scopes`. The compiled safety, not
     * the candidate's: an override that turns a GET into a write must not
     * leave the tool behind the read scope. The scopes and abilities of its
     * parents and traits are then added, so they only ever ask for more.
     */
    public function authority(ToolCandidate $candidate, ?Safety $safety = null): Authority
    {
        $declared = $candidate->declared ?? new Declared;
        $scopes = $declared->scopes;
        $abilities = $declared->abilities;

        if ($scopes === [] && $safety !== null && is_array($defaults = $this->defaultScopes())) {
            $scopes = [$safety->readOnly ? $defaults['read'] : $defaults['write']];
        }

        if ($safety !== null) {
            $scopes = array_values(array_unique([...$scopes, ...$declared->inheritedScopes]));
            $abilities = array_values(array_unique([...$abilities, ...$declared->inheritedAbilities]));
        }

        // A declared answer wins either way: a configuration entry may turn
        // confirmation off for one destructive tool, as it may turn it on
        // for a harmless one. Only `security.destructive = deny`, asked
        // before this, is beyond its reach.
        $confirm = $declared->confirm ?? (
            $candidate->safety?->destructive === true
            && $this->config->string('mcp-bridge.security.destructive', 'confirm') === 'confirm'
        );

        return new Authority(
            scopes: $scopes,
            abilities: $abilities,
            confirm: $confirm,
            confirmMessage: $declared->confirmMessage,
        );
    }
}
