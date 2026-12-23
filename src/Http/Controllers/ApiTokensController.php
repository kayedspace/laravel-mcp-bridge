<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Controllers;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Http\Concerns\ResolvesPanelUser;
use KayedSpace\McpBridge\Http\Requests\IssueApiTokenRequest;
use KayedSpace\McpBridge\Http\Resources\McpTokenResource;
use KayedSpace\McpBridge\Manifest\ManifestRepository;
use KayedSpace\McpBridge\Models\McpToken;
use KayedSpace\McpBridge\Server\ServerKeyResolver;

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
        protected ServerKeyResolver $servers,
    ) {}

    /**
     * The scopes travel with the list because the issue call accepts no
     * other, and a front end has nowhere else to learn them; `issue` says
     * whether it may offer the issue call at all.
     *
     * The answer is declared for an OpenAPI generator, which reads a class
     * under vendor by what it declares and never by its body, where the
     * resource and the meta are.
     *
     * @response array{data: McpTokenResource[], meta: array{scopes: string[], issue: bool}}
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $this->gate->authorize('viewAny', McpToken::class);

        return McpTokenResource::collection($this->tokensOf($this->user($request))->latest()->get())->additional([
            'meta' => [
                'scopes' => $this->manifest->scopes(),
                'issue' => $this->gate->allows('create', McpToken::class),
            ],
        ]);
    }

    /**
     * The only response that carries the plain token; it is never stored, so
     * it cannot be asked for again. Beside it, each server's address on this
     * host, which is where the token is pasted along with it.
     */
    public function store(IssueApiTokenRequest $request): JsonResponse
    {
        $issued = $this->issueToken($this->user($request), $request);

        return new JsonResponse([
            'data' => new McpTokenResource($issued->accessToken),
            'plain_text' => $issued->plainText,
            'servers' => $this->servers->addresses(),
        ], 201);
    }

    public function destroy(string $token): McpTokenResource
    {
        // Found for anyone and then authorised, so someone else's token is a
        // 403 rather than the panel's 404. By key rather than route binding,
        // which needs SubstituteBindings in middleware the application picks.
        $record = McpToken::query()->findOrFail($token);

        $this->gate->authorize('delete', $record);

        $record->revoke();

        return new McpTokenResource($record);
    }
}
