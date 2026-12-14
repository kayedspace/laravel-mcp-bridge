<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Requests;

use Illuminate\Config\Repository;
use Illuminate\Foundation\Http\FormRequest;
use KayedSpace\McpBridge\Support\Duration;

/**
 * What the panel's issue form sends. Authorisation is the panel middleware's,
 * which ran before this request was built, so there is no authorize() and
 * the request passes as Laravel passes one without it. Open to extension for
 * the token API's request, which narrows these rules rather than restating
 * them.
 */
class IssueTokenRequest extends FormRequest
{
    /** @return array<string, list<string>> */
    public function rules(Repository $config): array
    {
        // With tokens.max_lifetime set, a token must expire and no later than
        // the cap, so the form says so instead of silently shortening it.
        $max = Duration::seconds($config->get('mcp-bridge.tokens.max_lifetime'), 0);
        $days = $max > 0 ? max(1, intdiv($max, 86400)) : 3650;

        return [
            'name' => ['required', 'string', 'max:100'],
            'scopes' => ['nullable', 'array'],
            'scopes.*' => ['string', 'max:100'],
            'other_scopes' => ['nullable', 'string', 'max:500'],
            'client' => ['nullable', 'string', 'max:100'],
            'expires_in_days' => [$max > 0 ? 'required' : 'nullable', 'integer', 'min:1', "max:{$days}"],
        ];
    }

    /**
     * The ticked scopes and the typed ones as one list. `*` alone is every
     * scope; nothing ticked and nothing typed is a token that holds nothing,
     * which is a choice the form states rather than a default it silently
     * widens.
     *
     * @return list<string>
     */
    public function scopes(): array
    {
        $ticked = $this->validated('scopes') ?? [];
        $typed = $this->validated('other_scopes');

        $scopes = [
            ...(is_array($ticked) ? $ticked : []),
            ...(is_string($typed) ? explode(',', $typed) : []),
        ];

        $scopes = array_values(array_unique(array_filter(array_map(
            fn (mixed $scope): string => is_string($scope) ? trim($scope) : '',
            $scopes,
        ), fn (string $scope): bool => $scope !== '')));

        return in_array('*', $scopes, true) ? ['*'] : $scopes;
    }
}
