<?php

declare(strict_types=1);

namespace KayedSpace\McpBridge\Http\Controllers;

use Illuminate\Auth\AuthenticationException;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as Auth;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use KayedSpace\McpBridge\Attributes\McpIgnore;
use KayedSpace\McpBridge\Data\Field;
use KayedSpace\McpBridge\Models\McpUpload;
use KayedSpace\McpBridge\Security\ScopeGate;
use KayedSpace\McpBridge\Server\RequestUploadTool;
use KayedSpace\McpBridge\Uploads\UploadLinks;
use KayedSpace\McpBridge\Uploads\UploadStore;
use KayedSpace\McpBridge\Uploads\UploadTrail;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page behind an upload link, and the file sent to it.
 *
 * Whoever holds the address may send the file, unless `uploads.link.guard`
 * says who has to be signed in. What the gate asks of every tool is asked of
 * the person the link was made for, since the agent asked in their name: a
 * tool switched off since, or a person let go, takes no file.
 *
 * Never a tool: it is a person's own screen.
 */
#[McpIgnore]
final class UploadController
{
    /** What the page can say, with the status it says it with. */
    protected const STATUS = ['open' => 200, 'invalid' => 422, 'received' => 200, 'used' => 410, 'ended' => 410, 'refused' => 403];

    public function __construct(
        protected UploadLinks $links,
        protected UploadStore $uploads,
        protected UploadTrail $trail,
        protected ScopeGate $gate,
        protected Auth $auth,
        protected Repository $config,
        protected ValidationFactory $validator,
        protected ResponseFactory $responses,
    ) {}

    public function show(Request $request, string $upload): Response
    {
        $link = $this->links->find($request, $upload);

        return $this->answer($request, $link, $this->state($request, $link));
    }

    public function store(Request $request, string $upload): Response
    {
        $link = $this->links->find($request, $upload);
        $state = $this->state($request, $link);
        $field = $link === null ? null : $this->links->field($link, $this->links->tool($link));

        if ($state !== 'open' || $link === null || $field === null) {
            return $this->answer($request, $link, $state);
        }

        $file = $request->file('file');

        // PHP refused it before anyone could look, and says only that it failed.
        if ($file instanceof UploadedFile && in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            return $this->answer($request, $link, 'invalid', __('mcp-bridge::upload.invalid.size', ['size' => $this->size($this->links->bytes($field))]));
        }

        $validator = $this->validator->make(['file' => $file], ['file' => $this->links->rules($field)], [], ['file' => __('mcp-bridge::upload.file')]);

        if ($validator->fails() || ! $file instanceof UploadedFile) {
            $error = $validator->errors()->first('file');

            // An application with no validation lines in the page's language has only their keys.
            return $this->answer($request, $link, 'invalid', str_starts_with($error, 'validation.') ? __('mcp-bridge::upload.invalid.text') : $error);
        }

        if (! $this->uploads->receive($link, $file)) {
            return $this->answer($request, $link->refresh(), $link->isAwaited() ? 'ended' : 'used');
        }

        $this->trail->record(RequestUploadTool::NAME, (string) $link->server, $link->uploader_type, $link->uploader_id, [
            'tool' => $link->tool,
            'field' => $link->field,
            'name' => $link->name,
            'size' => $link->size,
        ]);

        return $this->answer($request, $link, 'received');
    }

    /** Where a link stands for whoever opened it. */
    protected function state(Request $request, ?McpUpload $link): string
    {
        $tool = $link === null ? null : $this->links->tool($link);

        if ($link === null || $tool === null) {
            return 'ended';
        }

        if (! $this->isTheirs($link)) {
            return 'refused';
        }

        if (! $link->isAwaited()) {
            return 'used';
        }

        $owner = $link->owner();

        // The gate asks nothing about nobody, so a person who was deleted is
        // turned away here. One who is not a model cannot be looked up.
        if ($owner === null && is_a($link->uploader_type, Model::class, true)) {
            return 'refused';
        }

        foreach ([[RequestUploadTool::NAME, 'upload'], [$tool->name, $tool->source]] as [$name, $source]) {
            if ($this->gate->turnedAway($name, $source, $tool->server, $owner) !== null) {
                return 'refused';
            }
        }

        return $this->links->isInPlace($request, $link) ? 'open' : throw new RuntimeException(
            "The page of an upload link stores on another [{$link->disk}] disk than the tenant the link was made in, so no tool would find the file. "
            .'Add the middleware that identifies the tenant to mcp-bridge.uploads.link.middleware.',
        );
    }

    /**
     * Whether the page is one the link opens on, and the person at it the
     * one it was made for, asked only where a guard is named. Nobody signed
     * in is sent to sign in, the way the application sends any guest.
     */
    protected function isTheirs(McpUpload $link): bool
    {
        $guard = UploadLinks::guard($this->config);

        if (! $this->uploads->opensHere($link, signedIn: $guard !== null)) {
            return false;
        }

        if ($guard === null) {
            return true;
        }

        $user = $this->auth->guard($guard)->user();

        return $user instanceof Authenticatable
            ? $link->belongsToActor($user)
            : throw new AuthenticationException(guards: [$guard]);
    }

    /**
     * The page for a browser, and JSON for whatever does not ask for one, as
     * a shell does.
     */
    protected function answer(Request $request, ?McpUpload $link, string $state, ?string $error = null): Response
    {
        $message = $error ?? __("mcp-bridge::upload.{$state}.text", ['name' => $link->name ?? '']);
        $status = self::STATUS[$state];

        $response = $request->prefers(['application/json', 'text/html']) === 'text/html'
            ? $this->responses->view('mcp-bridge::upload', ['state' => $state, 'message' => $message, ...$this->about($link, $state)], $status)
            : $this->responses->json([
                'message' => $message,
                ...($error === null ? [] : ['errors' => ['file' => [$error]]]),
                ...($state === 'received' ? ['upload_id' => $link?->id, 'name' => $link?->name, 'size' => $link?->size] : []),
            ], $status);

        // The address is a secret, so it is neither kept nor passed on.
        $response->headers->add([
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex',
            'X-Frame-Options' => 'DENY',
        ]);

        return $response;
    }

    /** @return array<string, mixed> what a page that takes a file says of it; nothing on one that does not */
    protected function about(?McpUpload $link, string $state): array
    {
        $tool = $link === null ? null : $this->links->tool($link);
        $field = $link === null ? null : $this->links->field($link, $tool);

        if ($link === null || $tool === null || $field === null || ! in_array($state, ['open', 'invalid'], true)) {
            return [];
        }

        return [
            'person' => $link->ownerName(),
            'tool' => $tool->title ?? Str::headline($tool->name),
            'field' => Str::headline(Str::afterLast(Field::unstarred($field->path), '.')),
            'accept' => $this->links->accept($field),
            'types' => array_values(array_unique(array_map(fn (string $type): string => UploadLinks::endings($type)[0] ?? $type, $this->links->types($field)))),
            'size' => $this->size($this->links->bytes($field)),
        ];
    }

    /** `Number::fileSize()` needs the intl extension, which this package does not. */
    protected function size(int $bytes): string
    {
        return $bytes < 1024 * 1024 ? round($bytes / 1024, 1).' KB' : round($bytes / 1024 / 1024, 1).' MB';
    }
}
