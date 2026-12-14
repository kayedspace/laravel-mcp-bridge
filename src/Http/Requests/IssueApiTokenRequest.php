<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Requests;

use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Validation\Rule;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;

/**
 * What the token API's issue call sends: the panel's fields, with the scopes
 * held to the ones a tool declares, or `*`. A front end builds its choice
 * from the list the token API reports, so a scope outside it is a typo or a
 * scope no tool checks, and the panel's free-text field for those has no
 * counterpart here.
 *
 * Its own request rather than the panel's because no middleware authorised
 * it first: the policy is asked here, before the body is validated, so a
 * caller the policy refuses is told 403 rather than what their input lacks.
 */
final class IssueApiTokenRequest extends IssueTokenRequest
{
    public function authorize(Gate $gate): bool
    {
        return $gate->allows('create', McpToken::class);
    }

    /**
     * The manifest is optional only to keep the parent's signature; the
     * container resolves it on every call.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(Repository $config, ?ManifestRepository $manifest = null): array
    {
        return [
            ...parent::rules($config),
            'scopes.*' => ['string', Rule::in(['*', ...($manifest?->scopes() ?? [])])],
            'other_scopes' => ['prohibited'],
        ];
    }
}
