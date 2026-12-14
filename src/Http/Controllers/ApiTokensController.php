<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Http\Concerns\ResolvesPanelUser;
use KayedSpace\McpBridge\Http\Requests\IssueApiTokenRequest;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;

/**
 * The panel's tokens page as JSON, for a front end that draws its own: the
 * signed-in user's tokens, issued and revoked by them.
 *
 * Ignored by discovery in every mode, because under a prefix that discovery
 * reads, an agent holding a narrow token could otherwise call this to mint
 * itself a wider one.
 */
#[McpIgnore]
final class ApiTokensController
{
    use ResolvesPanelUser;

    public function __construct(
        protected Gate $gate,
        protected ManifestRepository $manifest,
    ) {}

    /**
     * The scopes travel with the list because the issue call accepts no
     * other, and a front end has nowhere else to learn them.
     *
     * @return array{data: array<int, array<string, mixed>>, meta: array{scopes: list<string>}}
     */
    public function index(Request $request): array
    {
        $this->gate->authorize('viewAny', McpToken::class);

        return [
            'data' => $this->tokensOf($this->user($request))->latest()->get()
                ->map(fn (McpToken $token): array => $this->present($token))
                ->all(),
            'meta' => ['scopes' => $this->manifest->scopes()],
        ];
    }

    /** The only response that carries the plain token; it is never stored, so it cannot be asked for again. */
    public function store(IssueApiTokenRequest $request): JsonResponse
    {
        $issued = $this->issueToken($this->user($request), $request);

        return new JsonResponse([
            'data' => $this->present($issued->accessToken),
            'plain_text' => $issued->plainText,
        ], 201);
    }

    public function destroy(string $token): JsonResponse
    {
        // Found for anyone and then authorised, so someone else's token is a
        // 403 rather than the panel's 404. By key rather than route binding,
        // which needs SubstituteBindings in middleware the application picks.
        $record = McpToken::query()->findOrFail($token);

        $this->gate->authorize('delete', $record);

        $record->revoke();

        return new JsonResponse(['data' => $this->present($record)]);
    }

    /**
     * A token as the panel shows it, field by field, so a column the table
     * gains, the hash among them, is never published by accident.
     *
     * @return array<string, mixed>
     */
    protected function present(McpToken $token): array
    {
        return [
            'id' => $token->getKey(),
            'name' => $token->name,
            'scopes' => $token->scopes,
            'client' => $token->client,
            'usable' => $token->isUsable(),
            'last_used_at' => $token->last_used_at,
            'expires_at' => $token->expires_at,
            'revoked_at' => $token->revoked_at,
            'created_at' => $token->getAttribute('created_at'),
        ];
    }
}
